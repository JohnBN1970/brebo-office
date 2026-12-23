<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Intake/OfficeProductionRuntime.php';
\Brebo\Office\Intake\OfficeProductionRuntime::requireDispatchedHandler(__FILE__, $_SERVER);


// Native Office project dossier. Never contacts Drupal.
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
$liveClockNonce=base64_encode(random_bytes(18));
$liveClockCsp=getenv('OFFICE_BASE_PATH')==='/office-test'?" script-src 'nonce-{$liveClockNonce}'; connect-src 'self';":"";
header("Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'self' 'unsafe-inline';".$liveClockCsp." form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
if (!in_array(($_SERVER['REQUEST_METHOD'] ?? ''), ['GET', 'POST'], true)) {
  header('Allow: GET, POST');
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
  // Project detail uses the same native project schema as the portfolio.
  // Do not require legacy project classes absent from the VPS release.
  require_once dirname(__DIR__) . '/src/Project/OfficeNativeProjectAccess.php';
  $dsn = getenv('OFFICE_INTAKE_PDO_DSN');
  if (!is_string($dsn) || $dsn === '') throw new RuntimeException('Office database unavailable.');
  $db = new PDO($dsn, getenv('OFFICE_INTAKE_DB_USER') ?: '', getenv('OFFICE_INTAKE_DB_PASSWORD') ?: '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_EMULATE_PREPARES => false,
  ]);
  $sessions = new \Brebo\Office\Intake\WebsiteOfficeCrmCookieSessionProvider(
    new \Brebo\Office\Intake\WebsiteOfficeCrmSessionRepository($db), $_COOKIE, time()
  );
  $operator = $sessions->currentOperator();
  if ($operator === null) {
    $queryRouter = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) === '/index.php';
    header('Location: ' . (\Brebo\Office\Intake\OfficeMount::isTest() ? \Brebo\Office\Intake\OfficeMount::route('inloggen') : ($queryRouter ? '/index.php?office_route=inloggen' : '/office/inloggen')), true, 302);
    exit;
  }
  $projectId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
  if (!is_int($projectId)) {
    http_response_code(400);
    exit('Ongeldig projectnummer.');
  }
  if (!(new \Brebo\Office\Project\OfficeNativeProjectAccess($db))->canRead((int) $operator->operatorId, $projectId)) {
    http_response_code(404);
    exit('Project niet gevonden.');
  }
  $projectQuery = $db->prepare('SELECT id, code, title, status FROM office_projects WHERE id = :project_id LIMIT 1');
  $projectQuery->execute([':project_id' => $projectId]);
  $project = $projectQuery->fetch(PDO::FETCH_ASSOC) ?: null;
  if ($project === null) {
    http_response_code(404);
    exit('Project niet gevonden.');
  }
  $canManage = (new \Brebo\Office\Project\OfficeNativeProjectAccess($db))->canManage((int) $operator->operatorId, $projectId);
  // Project mail confirms existing context links, not a second mailbox.
  if (isset($_POST['project_mail_action'])) {
    require_once dirname(__DIR__).'/src/Mail/OfficeProjectMailDossier.php';
    $cookie=$_COOKIE['office_project_csrf']??null; $csrf=$_POST['csrf']??null;
    if (($_SERVER['REQUEST_METHOD']??'')!=='POST' || !$canManage
        || !\Brebo\Office\Mail\OfficeProjectMailDossier::enabled()
        || !is_string($cookie) || !is_string($csrf) || strlen($csrf)!==64 || !ctype_xdigit($csrf)
        || !hash_equals($cookie,$csrf)) { http_response_code(403); exit('Mailkoppeling niet toegestaan.'); }
    $message=filter_var($_POST['message_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $action=$_POST['project_mail_action'];
    if (!is_int($message) || !is_string($action) || !in_array($action,['link','unlink'],true)) { http_response_code(422); exit('Ongeldige mailkoppeling.'); }
    try {
      (new \Brebo\Office\Mail\OfficeProjectMailDossier($db))->change((string)$operator->operatorId,(int)$projectId,$message,$action);
      header('Location: /office-test/projecten/detail?id='.$projectId.'&tab=dossier&category=email&mail_saved=1',true,303); exit;
    } catch (\DomainException $error) { http_response_code(403); exit('Geen toegang tot bericht of project.'); }
      catch (\Throwable $error) { error_log('Office project mail link unavailable: '.$error::class); http_response_code(503); exit('Mailkoppeling tijdelijk niet beschikbaar.'); }
  }
  // Native dossier actions reuse the authorized project and private document registry.
  if (isset($_GET['dossier_document']) || isset($_POST['dossier_action'])) {
    if (!\Brebo\Office\Intake\OfficeMount::isTest()) { http_response_code(403); exit('Dossieractie niet toegestaan.'); }
    require_once dirname(__DIR__).'/src/Project/OfficeProjectDossier.php';
    try {
      $dossierService = new \Brebo\Office\Project\OfficeProjectDossier($db,
        new \Brebo\Office\Documents\OfficePrivateFileStorage((string)getenv('OFFICE_DOCUMENT_STORAGE_ROOT')));
      if (isset($_GET['dossier_document'])) {
        if (($_SERVER['REQUEST_METHOD']??'')!=='GET') { http_response_code(405); exit; }
        $documentId=filter_var($_GET['dossier_document'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if (!is_int($documentId)) { http_response_code(404); exit; }
        $file=$dossierService->download((int)$operator->operatorId,$projectId,$documentId);
        $read=($_GET['read']??'')==='1' && $file['mime_type']==='text/plain' && filesize($file['path'])<=60000;
        header('Content-Type: '.($read?'text/plain; charset=utf-8':'application/octet-stream'));
        header('Content-Disposition: '.($read?'inline':'attachment')."; filename*=UTF-8''".rawurlencode($file['filename']));
        header('Content-Length: '.filesize($file['path']));
        readfile($file['path']); exit;
      }
      $cookie=$_COOKIE['office_project_csrf']??null; $csrf=$_POST['csrf']??null;
      if (($_SERVER['REQUEST_METHOD']??'')!=='POST' || !$canManage || ($_POST['dossier_action']??'')!=='save'
          || !is_string($cookie) || !is_string($csrf) || strlen($csrf)!==64 || !ctype_xdigit($csrf)
          || !hash_equals($cookie,$csrf)) { http_response_code(403); exit('Dossieractie niet toegestaan.'); }
      if ((int)($_SERVER['CONTENT_LENGTH']??0)>27*1024*1024) { http_response_code(413); exit('Bestand te groot.'); }
      $tab=is_string($_GET['tab']??null)?$_GET['tab']:'';
      $category=$_POST['category']??null; $title=$_POST['title']??null; $note=$_POST['note']??null;
      if (!is_string($category) || !isset(\Brebo\Office\Project\OfficeProjectDossier::forTab($tab)[$category])
          || !is_string($title) || !is_string($note)) throw new \InvalidArgumentException('invalid_dossier_entry');
      $upload=$_FILES['file']??['error'=>UPLOAD_ERR_NO_FILE];
      if (!is_array($upload) || !is_int($upload['error']??null)) throw new \InvalidArgumentException('invalid_upload');
      if ($upload['error']!==UPLOAD_ERR_NO_FILE) {
        if (trim($note)!=='') throw new \InvalidArgumentException('select_file_or_note');
        $dossierService->upload((int)$operator->operatorId,$projectId,$category,$title,$upload);
      } else {
        $dossierService->note((int)$operator->operatorId,$projectId,$category,$title,$note);
      }
      header('Location: /office-test/projecten/detail?id='.$projectId.'&tab='.$tab.'&category='.rawurlencode($category).'&dossier_saved=1',true,303); exit;
    } catch (\DomainException $error) { http_response_code(403); exit('Geen toegang tot dit dossier.'); }
      catch (\InvalidArgumentException $error) { http_response_code(422); exit('Controleer onderwerp, categorie, bestandstype en grootte. Kies tekst of één bestand.'); }
      catch (\Throwable $error) {
        error_log('Office project dossier action unavailable: '.$error::class);
        http_response_code(isset($_GET['dossier_document'])?404:503); exit('Dossierregistratie of bestand niet beschikbaar.');
      }
  }
  // Engineering drafts are test-only, project-scoped and require native project management rights.
  if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['engineering_action'])) {
    if (!\Brebo\Office\Intake\OfficeMount::isTest()
        || getenv('OFFICE_TEST_ENGINEERING_ENABLED') !== 'enabled'
        || !$canManage || !in_array($_POST['engineering_action'], ['create_draft', 'record_answer', 'approve_answer'], true)) {
      http_response_code(403); exit('Engineeringactie niet toegestaan.');
    }
    $csrf = $_POST['csrf'] ?? null;
    $cookie = $_COOKIE['office_project_csrf'] ?? null;
    if (!is_string($csrf) || !is_string($cookie) || strlen($csrf) !== 64
        || !ctype_xdigit($csrf) || !hash_equals($cookie, $csrf)) {
      http_response_code(403); exit('Ongeldige formulierbeveiliging.');
    }
    if ($_POST['engineering_action'] === 'record_answer') {
      $memoId = filter_var($_POST['engineering_memo_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
      $questionId = filter_var($_POST['engineering_question_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
      $buildingId = filter_var($_POST['engineering_building_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
      $answer = $_POST['engineering_answer'] ?? null;
      $sourceRef = $_POST['engineering_answer_source_ref'] ?? null;
      if (!is_int($memoId) || !is_int($questionId) || !is_int($buildingId)
          || !is_string($answer) || !is_string($sourceRef)
          || trim($answer) === '' || trim($sourceRef) === ''
          || mb_strlen($answer) > 10000 || mb_strlen($sourceRef) > 512) {
        http_response_code(422); exit('Ongeldig technisch antwoord of bronverwijzing.');
      }
      try {
        $buildingQuery = $db->prepare('SELECT 1 FROM office_project_buildings WHERE project_id = :project_id AND building_id = :building_id LIMIT 1');
        $buildingQuery->execute([':project_id' => $projectId, ':building_id' => $buildingId]);
        if (!$buildingQuery->fetchColumn()) {
          http_response_code(403); exit('Gebouw behoort niet tot dit project.');
        }
        $memoQuery = $db->prepare('SELECT 1 FROM office_engineering_memos WHERE id = :memo_id AND project_id = :project_id AND building_id = :building_id LIMIT 1');
        $memoQuery->execute([':memo_id' => $memoId, ':project_id' => $projectId, ':building_id' => $buildingId]);
        if (!$memoQuery->fetchColumn()) {
          http_response_code(403); exit('Engineeringmemo behoort niet tot dit project.');
        }
        require_once dirname(__DIR__) . '/src/Engineering/OfficeEngineeringMemoRepository.php';
        (new \Brebo\Office\Engineering\OfficeEngineeringMemoRepository($db))
          ->recordQuestionAnswer($memoId, $questionId, $buildingId, $answer, $sourceRef, (string) $operator->operatorId);
      } catch (\RuntimeException $error) {
        http_response_code(403); exit('Technisch antwoord registreren geweigerd.');
      } catch (\Throwable $error) {
        error_log('office_engineering_answer_recording_failed: '.$error::class);
        http_response_code(503); exit('Technisch antwoord kon niet worden geregistreerd.');
      }
      header('Location: '.\Brebo\Office\Intake\OfficeMount::basePath()
        .'/projecten/detail?id='.$projectId.'&tab=werkvoorbereiding&engineering_answer_saved=1', true, 303);
      exit;
    }
    if ($_POST['engineering_action'] === 'approve_answer') {
      $memoId = filter_var($_POST['engineering_memo_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
      $questionId = filter_var($_POST['engineering_question_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
      $buildingId = filter_var($_POST['engineering_building_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
      if (!is_int($memoId) || !is_int($questionId) || !is_int($buildingId)) {
        http_response_code(422); exit('Ongeldige engineeringselectie.');
      }
      try {
        require_once dirname(__DIR__) . '/src/Engineering/OfficeEngineeringMemoRepository.php';
        require_once dirname(__DIR__) . '/src/Engineering/OfficeEngineeringAnswerApprovalController.php';
        \Brebo\Office\Engineering\OfficeEngineeringAnswerApprovalController::approve(
          $db, new \Brebo\Office\Project\OfficeNativeProjectAccess($db),
          (int) $operator->operatorId, $projectId, $memoId, $questionId, $buildingId
        );
      } catch (\RuntimeException $error) {
        http_response_code(403); exit('Technische antwoordgoedkeuring geweigerd.');
      } catch (\Throwable $error) {
        error_log('office_engineering_answer_approval_failed: '.$error::class);
        http_response_code(503); exit('Technisch antwoord kon niet worden goedgekeurd.');
      }
      header('Location: '.\Brebo\Office\Intake\OfficeMount::basePath()
        .'/projecten/detail?id='.$projectId.'&tab=werkvoorbereiding&engineering_approved=1', true, 303);
      exit;
    }
    $engineeringBuildingId = filter_var($_POST['engineering_building_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!is_int($engineeringBuildingId)) {
      http_response_code(422); exit('Selecteer een gebouw.');
    }
    $engineeringBuildingQuery = $db->prepare('SELECT 1 FROM office_project_buildings WHERE project_id = :project_id AND building_id = :building_id LIMIT 1');
    $engineeringBuildingQuery->execute([':project_id' => $projectId, ':building_id' => $engineeringBuildingId]);
    if (!$engineeringBuildingQuery->fetchColumn()) {
      http_response_code(403); exit('Gebouw behoort niet tot dit project.');
    }
    $discipline = (string) ($_POST['engineering_discipline'] ?? '');
    $question = trim((string) ($_POST['engineering_question'] ?? ''));
    $sourceRef = trim((string) ($_POST['engineering_source_ref'] ?? ''));
    $partRef = trim((string) ($_POST['engineering_building_part_ref'] ?? ''));
    $postedProject = filter_var($_POST['engineering_project_id'] ?? null, FILTER_VALIDATE_INT);
    if ($postedProject !== $projectId || mb_strlen($question) > 4000
        || mb_strlen($sourceRef) > 512 || mb_strlen($partRef) > 190) {
      http_response_code(422); exit('Ongeldige engineeringvraag.');
    }
    try {
      require_once dirname(__DIR__) . '/src/Engineering/OfficeEngineeringReview.php';
      require_once dirname(__DIR__) . '/src/Engineering/OfficeEngineeringMemoRepository.php';
      $memo = \Brebo\Office\Engineering\OfficeEngineeringReview::draft(
        ['project_id' => $projectId, 'building_id' => $engineeringBuildingId],
        [['discipline' => $discipline, 'question' => $question,
          'source_ref' => $sourceRef, 'building_part_id' => $partRef ?: null]]
      );
      (new \Brebo\Office\Engineering\OfficeEngineeringMemoRepository($db))
        ->createDraft($memo, (string) $operator->operatorId);
    } catch (\InvalidArgumentException $error) {
      http_response_code(422); exit('Controleer discipline, vraag en bronverwijzing.');
    } catch (\Throwable $error) {
      error_log('office_engineering_draft_failed: '.$error::class);
      http_response_code(503); exit('Engineeringconcept kon niet worden opgeslagen.');
    }
    header('Location: '.\Brebo\Office\Intake\OfficeMount::basePath()
      .'/projecten/detail?id='.$projectId.'&tab=werkvoorbereiding&engineering_saved=1', true, 303);
    exit;
  }
  // Office-test draft creation: project and actor are server-derived.
  if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['handover_action'])) {
    if (!\Brebo\Office\Intake\OfficeMount::isTest() || !$canManage || $_POST['handover_action'] !== 'create') {
      http_response_code(403); exit('Opleverrapportage aanmaken niet toegestaan.');
    }
    $csrf = $_POST['csrf'] ?? null;
    $cookie = $_COOKIE['office_project_csrf'] ?? null;
    if (!is_string($csrf) || !is_string($cookie) || strlen($csrf) !== 64
        || !ctype_xdigit($csrf) || !hash_equals($cookie, $csrf)) {
      http_response_code(403); exit('Ongeldige formulierbeveiliging.');
    }
    $title = trim((string)($_POST['handover_title'] ?? ''));
    $notes = trim((string)($_POST['handover_notes'] ?? ''));
    if ($title === '' || mb_strlen($title) > 180 || mb_strlen($notes) > 5000) {
      http_response_code(422); exit('Titel verplicht (maximaal 180 tekens); toelichting maximaal 5000 tekens.');
    }
    try {
      $stmt = $db->prepare("INSERT INTO office_project_handover_reports
        (project_id, title, notes, status, created_by_operator_id, created_at)
        VALUES (?, ?, ?, 'draft', ?, CURRENT_TIMESTAMP)");
      $stmt->execute([$projectId, $title, $notes, (int)$operator->operatorId]);
    } catch (\PDOException $error) {
      error_log('Office-test handover draft creation failed: '.get_class($error).' code='.$error->getCode());
      http_response_code(503); exit('Opleverrapportage kon niet worden opgeslagen. Controleer de testmigratie.');
    }
    header('Location: '.\Brebo\Office\Intake\OfficeMount::basePath().'/projecten/detail?id='.$projectId.'&tab=oplevering&handover_saved=1', true, 303);
    exit;
  }
  // Explicit existing-building association, reusing the canonical Office building writer.
  // Project membership is checked above; never accept an operator ID or a new building from POST.
  if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['building_link_action'])) {
    if (!\Brebo\Office\Intake\OfficeMount::isTest() || !$canManage
        || $_POST['building_link_action'] !== 'link_existing_building') {
      http_response_code(403);
      exit('Gebouw koppelen niet toegestaan.');
    }
    $csrf = $_POST['csrf'] ?? null;
    $cookie = $_COOKIE['office_project_csrf'] ?? null;
    if (!is_string($csrf) || !is_string($cookie) || strlen($csrf) !== 64
        || !ctype_xdigit($csrf) || !hash_equals($cookie, $csrf)) {
      http_response_code(403);
      exit('Ongeldige formulierbeveiliging.');
    }
    $buildingId = filter_var($_POST['building_id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
    if (!is_int($buildingId)) {
      http_response_code(400);
      exit('Selecteer een bestaand gebouw.');
    }
    try {
      require_once dirname(__DIR__) . '/src/Buildings/OfficeBuildingRepository.php';
      (new \Brebo\Office\Buildings\OfficeBuildingRepository($db))->linkProject(
        (string)$projectId, (string)$buildingId,
        static fn(string $authorizedProjectId): bool => $canManage && $authorizedProjectId === (string)$projectId
      );
    } catch (\InvalidArgumentException $error) {
      http_response_code(422);
      exit('Gebouw niet beschikbaar of koppeling geweigerd.');
    } catch (\Throwable $error) {
      error_log('Office project building link failed: '.get_class($error));
      http_response_code(503);
      exit('Gebouwkoppeling tijdelijk niet beschikbaar.');
    }
    header('Location: '.\Brebo\Office\Intake\OfficeMount::basePath().'/projecten/detail?id='.$projectId.'&tab=gebouwen', true, 303);
    exit;
  }
  // Native draft planning, scoped to authenticated project managers and Office-test.
  if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['planning_action'])) {
    $planningAction = $_POST['planning_action'];
    if (!\Brebo\Office\Intake\OfficeMount::isTest()
        || getenv('OFFICE_TEST_PROJECT_PLANNING_ENABLED') !== 'enabled'
        || !$canManage || !in_array($planningAction, ['create_draft', 'update_draft', 'record_progress', 'publish_baseline'], true)) {
      http_response_code(403); exit('Planning bewerken niet toegestaan.');
    }
    $csrf = $_POST['csrf'] ?? null;
    $cookie = $_COOKIE['office_project_csrf'] ?? null;
    if (!is_string($csrf) || !is_string($cookie) || strlen($csrf) !== 64
        || !ctype_xdigit($csrf) || !hash_equals($cookie, $csrf)) {
      http_response_code(403); exit('Ongeldige formulierbeveiliging.');
    }
    if ($planningAction === 'publish_baseline') {
      try {
        $raw=$_POST['baseline_revisions']??null;
        if(!is_string($raw)||strlen($raw)>100000) throw new \DomainException('Ongeldige basisplanning');
        $pairs=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
        if(!is_array($pairs)||$pairs===[]) throw new \DomainException('Lege basisplanning');
        $revisions=[];
        foreach($pairs as $pair){
          if(!is_array($pair)||count($pair)!==2||!isset($pair[0],$pair[1])||!is_int($pair[0])||!is_int($pair[1])||min($pair[0],$pair[1])<=0||isset($revisions[$pair[0]])) throw new \DomainException('Ongeldige activiteitrevisie');
          $revisions[$pair[0]]=$pair[1];
        }
        foreach(['OfficeProjectPlanningPolicy','OfficeProjectPlanningReadiness','OfficeProjectKickstartPolicy','OfficeProjectPlanningTakeoffGate','OfficeProjectPlanningWriter'] as $class) require_once dirname(__DIR__).'/src/Project/'.$class.'.php';
        (new \Brebo\Office\Project\OfficeProjectPlanningWriter($db))->publishBaseline((int)$projectId,(int)$operator->operatorId,$canManage,$revisions);
        header('Location: '.\Brebo\Office\Intake\OfficeMount::basePath().'/projecten/detail?id='.(int)$projectId.'&tab=planning&baseline_saved=1',true,303);
        exit;
      } catch(\DomainException|\JsonException $error){
        http_response_code(422); exit('Basisplanning niet vastgesteld: '.htmlspecialchars($error->getMessage(),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'));
      } catch(\Throwable $error){
        error_log('Office baseline publication failed: '.$error::class);
        http_response_code(503); exit('Basisplanning tijdelijk niet beschikbaar.');
      }
    }
    if ($planningAction === 'record_progress') {
      try {
        $activityId=filter_var($_POST['activity_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $revision=filter_var($_POST['revision']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $percent=filter_var($_POST['progress_percent']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>100]]);
        $note=$_POST['progress_note']??null;
        if ($activityId===false || $revision===false || $percent===false || !is_string($note)) throw new \DomainException('Ongeldige voortgangsgegevens.');
        require_once dirname(__DIR__).'/src/Project/OfficeProjectPlanningPolicy.php';
        require_once dirname(__DIR__).'/src/Project/OfficeProjectPlanningWriter.php';
        (new \Brebo\Office\Project\OfficeProjectPlanningWriter($db))->recordProgress((int)$projectId,$activityId,$revision,(int)$operator->operatorId,$canManage,$percent,$note);
        header('Location: '.\Brebo\Office\Intake\OfficeMount::basePath().'/projecten/detail?id='.(int)$projectId.'&tab=uitvoering&progress_saved=1',true,303);
        exit;
      } catch (\DomainException $error) {
        http_response_code(422); exit('Voortgang niet opgeslagen: '.htmlspecialchars($error->getMessage(),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'));
      } catch (\Throwable $error) {
        error_log('Office progress write failed: '.$error::class);
        http_response_code(503); exit('Voortgang tijdelijk niet beschikbaar.');
      }
    }
    $minutes = filter_var($_POST['planned_minutes'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>0, 'max_range'=>4294967295]]);
    $title = $_POST['title'] ?? null;
    if ($minutes === false || !is_string($title) || !preg_match('/\A.{1,255}\z/us', trim($title))) {
      http_response_code(422); exit('Ongeldige planningsgegevens.');
    }
    $dates = [];
    foreach (['starts_at','ends_at'] as $dateField) {
      $raw = $_POST[$dateField] ?? '';
      if (!is_string($raw)) {
        http_response_code(422); exit('Ongeldige datum of tijd.');
      }
      $raw = trim($raw);
      if ($raw === '') { $dates[$dateField] = null; continue; }
      $dt = \DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i', $raw);
      if (!$dt || $dt->format('Y-m-d\\TH:i') !== $raw) {
        http_response_code(422); exit('Ongeldige datum of tijd.');
      }
      $dates[$dateField] = $dt->format('Y-m-d H:i:s');
    }
    try {
      require_once dirname(__DIR__) . '/src/Project/OfficeProjectPlanningPolicy.php';
      require_once dirname(__DIR__) . '/src/Project/OfficeProjectPlanningWriter.php';
      $writer = new \Brebo\Office\Project\OfficeProjectPlanningWriter($db);
      $values = ['title'=>trim($title), 'planned_minutes'=>$minutes, ...$dates];
      if ($planningAction === 'create_draft') {
        $nodeId = filter_var($_POST['wbs_node_id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        $code = $_POST['code'] ?? null;
        if ($nodeId === false || !is_string($code)) throw new \DomainException('Kies een werkpakket en activiteitcode.');
        $writer->createDraft((int)$projectId, $nodeId, (int)$operator->operatorId, $canManage, trim($code), $values);
      } else {
        $activityId = filter_var($_POST['activity_id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        $revision = filter_var($_POST['revision'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        if ($activityId === false || $revision === false) throw new \DomainException('Ongeldige activiteit of revisie.');
        $writer->updateDraft((int)$projectId, $activityId, $revision, (int)$operator->operatorId, $canManage, $values);
      }
      header('Location: '.\Brebo\Office\Intake\OfficeMount::basePath().'/projecten/detail?id='.(int)$projectId.'&tab=planning&saved=1', true, 303);
      exit;
    } catch (\DomainException|\InvalidArgumentException $planningWriteError) {
      http_response_code(422);
      exit('Planning niet opgeslagen: '.htmlspecialchars($planningWriteError->getMessage(), ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8'));
    } catch (\Throwable $planningWriteError) {
      error_log('Office planning write failed: '.get_class($planningWriteError));
      http_response_code(503); exit('Planning tijdelijk niet beschikbaar.');
    }
  }
  // WBS/RBS writes: only project managers in Office-test, with double-submit CSRF.
  if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['breakdown_action'])) {
    if (!\Brebo\Office\Intake\OfficeMount::isTest()
        || getenv('OFFICE_TEST_WBS_RBS_ENABLED') !== 'enabled' || !$canManage) {
      http_response_code(403);
      exit('WBS/RBS bewerken niet toegestaan.');
    }
    $csrf = $_POST['csrf'] ?? null;
    $cookie = $_COOKIE['office_project_csrf'] ?? null;
    if (!is_string($csrf) || !is_string($cookie) || strlen($csrf) !== 64
        || !ctype_xdigit($csrf) || !hash_equals($cookie, $csrf)) {
      http_response_code(403);
      exit('Ongeldige formulierbeveiliging.');
    }
    try {
      require_once dirname(__DIR__) . '/src/Project/OfficeProjectBreakdownWriter.php';
      $writer = new \Brebo\Office\Project\OfficeProjectBreakdownWriter($db);
      $action = $_POST['breakdown_action'];
      if ($action === 'create_wbs' || $action === 'create_rbs') {
        $parent = filter_var($_POST['parent_id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        $code=$_POST['code']??''; $title=$_POST['title']??''; $description=$_POST['description']??'';
        if (!is_string($code)||!is_string($title)||!is_string($description)||strlen($description)>64000) {
          throw new \InvalidArgumentException('Ongeldige werkpakketgegevens.');
        }
        if ($action==='create_wbs' && trim($code)==='') $code='WP-'.strtoupper(bin2hex(random_bytes(5)));
        $writer->create((int)$projectId, (int)$operator->operatorId,
          $action === 'create_wbs' ? 'wbs' : 'rbs',
          $code, $title, $parent === false ? null : $parent, $description);
      } elseif ($action === 'update_wbs') {
        $node = filter_var($_POST['node_id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        $revision = filter_var($_POST['revision'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        $title = $_POST['title'] ?? null;
        $description = $_POST['description'] ?? null;
        if ($node === false || $revision === false || !is_string($title) || !is_string($description)) {
          throw new \InvalidArgumentException('Ongeldige werkpakketgegevens.');
        }
        $writer->updatePackage((int)$projectId, $node, $revision, (int)$operator->operatorId, $title, $description);
      } elseif ($action === 'assign_risk') {
        $category = filter_var($_POST['category_id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        $risk = filter_var($_POST['risk_id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        if ($category === false || $risk === false) throw new \InvalidArgumentException('Categorie en risico verplicht.');
        $writer->assignRisk((int)$projectId, $category, $risk);
      } else {
        throw new \InvalidArgumentException('Onbekende WBS/RBS-actie.');
      }
      header('Location: ' . \Brebo\Office\Intake\OfficeMount::basePath() . '/projecten/detail?id=' . (int)$projectId . '&tab=wbs-rbs', true, 303);
      exit;
    } catch (\InvalidArgumentException|\DomainException $breakdownWriteError) {
      http_response_code(422);
      exit('WBS/RBS kon niet worden opgeslagen: ' . htmlspecialchars($breakdownWriteError->getMessage(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
    } catch (\PDOException $breakdownWriteError) {
      error_log('Office project breakdown write failed: '.$breakdownWriteError::class);
      http_response_code(503); exit('WBS/RBS tijdelijk niet beschikbaar.');
    }
  }
  // Startdossier actions use the authenticated Office operator and project ACL.
  // This branch is separate from housing-type writes and remains test-only.
  if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['kickstart_action'])) {
    if (!\Brebo\Office\Intake\OfficeMount::isTest()
      || getenv('OFFICE_TEST_PROJECT_KICKSTART_ENABLED') !== 'enabled'
      || !$canManage) {
      http_response_code(403);
      exit('Startdossier bewerken niet toegestaan.');
    }
    $token = $_COOKIE['office_project_csrf'] ?? null;
    if (!is_string($token) || strlen($token) !== 64 || !ctype_xdigit($token)) {
      http_response_code(403);
      exit('Ongeldige formulierbeveiliging.');
    }
    $schema = $db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('office_project_start_dossiers','office_project_start_approvals','office_project_start_events','office_project_start_questions')");
    if ((int)$schema->fetchColumn() !== 4) {
      http_response_code(503);
      exit('Startdossier nog niet geïnstalleerd.');
    }
    foreach (['OfficeProjectKickstartPolicy.php','OfficeProjectKickstartRepository.php','OfficeProjectKickstartQuestionsRepository.php','OfficeProjectKickstartReadModel.php','OfficeProjectKickstartActionHandler.php'] as $file) {
      require_once dirname(__DIR__) . '/src/Project/' . $file;
    }
    // Test-only server-controlled approval mode. Never read mode from POST,
    // cookies, preview role or browser storage.
    $kickstartApprovalMode = 'four_eyes';
    // Explicit opt-in only: schema and blueprint mode must both be present.
    // A missing table, invalid setting or disabled feature remains four-eyes.
    if (getenv('OFFICE_TEST_BLUEPRINT_APPROVAL_MODES_ENABLED') === 'enabled') {
      require_once dirname(__DIR__) . '/src/Approval/OfficeApprovalPolicy.php';
      require_once dirname(__DIR__) . '/src/Approval/OfficeBlueprintApprovalModeRepository.php';
      try {
        $kickstartApprovalMode = (new \Brebo\Office\Approval\OfficeBlueprintApprovalModeRepository($db))
          ->get('project_start', 'startdossier_release');
      } catch (\Throwable $approvalModeError) {
        $kickstartApprovalMode = 'four_eyes';
        error_log('Office-test blueprint approval mode unavailable; four-eyes enforced');
      }
    }
    $dossier = (new \Brebo\Office\Project\OfficeProjectKickstartReadModel($db))->forAuthorizedScope($projectId, 'project', 0);
    if ($dossier === null && ($_POST['kickstart_action'] ?? '') === 'create_dossier') {
      // Explicit self-assignment by the authenticated project manager.
      // No user ID from the browser is accepted as the project leader.
      if (!is_string($_POST['csrf_token'] ?? null)
        || !hash_equals($token, $_POST['csrf_token'])) {
        http_response_code(403);
        exit('Ongeldige formulierbeveiliging.');
      }
      try {
        (new \Brebo\Office\Project\OfficeProjectKickstartRepository($db))
          ->createForAuthorizedProject($projectId, (int)$operator->operatorId, (int)$operator->operatorId, $canManage);
      } catch (\Throwable $error) {
        http_response_code(409);
        exit('Startdossier kon niet worden aangemaakt.');
      }
      header('Location: ' . \Brebo\Office\Intake\OfficeMount::basePath() . '/projecten/detail?id=' . $projectId . '&tab=werkvoorbereiding', true, 303);
      exit;
    }
    if ($dossier === null) {
      http_response_code(404);
      exit('Startdossier niet gevonden.');
    }
    try {
      (new \Brebo\Office\Project\OfficeProjectKickstartActionHandler(
        new \Brebo\Office\Project\OfficeProjectKickstartRepository($db, $kickstartApprovalMode),
        new \Brebo\Office\Project\OfficeProjectKickstartQuestionsRepository($db)
      ))->handle($_POST, [
        'actor_user_id'=>(int)$operator->operatorId,
        'authorized_dossier_id'=>(int)$dossier['id'],
        'csrf_token'=>$token,
        'can_edit'=>$canManage,
        'can_submit'=>$canManage && (int)$dossier['project_leader_user_id'] === (int)$operator->operatorId,
        'can_approve'=>$canManage && ((string)$dossier['status'] === 'awaiting_first_approval' ? (int)$dossier['project_leader_user_id'] === (int)$operator->operatorId : ((string)$dossier['status'] === 'awaiting_second_approval' && (int)$dossier['project_leader_user_id'] !== (int)$operator->operatorId)),
      ]);
    } catch (\DomainException $error) {
      http_response_code(409);
      exit('Startdossieractie geweigerd: ' . htmlspecialchars($error->getMessage(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
    }
    header('Location: ' . \Brebo\Office\Intake\OfficeMount::basePath() . '/projecten/detail?id=' . $projectId . '&tab=werkvoorbereiding', true, 303);
    exit;
  }
  $writeMessage = null;
  if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $contractAction=in_array($_POST['action']??null,['create_project_contract','create_project_term','create_project_change'],true);
    if (!$canManage || (!$contractAction && getenv('OFFICE_HOUSING_TYPE_WRITE_ENABLED') !== 'enabled')) {
      http_response_code(403);
      exit('Bewerken niet toegestaan.');
    }
    $csrf = $_POST['csrf'] ?? null;
    $csrfCookie = $_COOKIE['office_project_csrf'] ?? null;
    if (!is_string($csrf) || !is_string($csrfCookie) || strlen($csrf) !== 64
      || !ctype_xdigit($csrf) || !hash_equals($csrfCookie, $csrf)) {
      http_response_code(403);
      exit('Ongeldige formulierbeveiliging.');
    }
    $action = $_POST['action'] ?? 'housing_type';
    if (in_array($action,['create_project_contract','create_project_term','create_project_change'],true)) {
      require_once dirname(__DIR__).'/src/Project/OfficeProjectFinanceControls.php';
      try {\Brebo\Office\Project\OfficeProjectFinanceControls::handle($db,(string)$operator->operatorId,$projectId,$_POST);}
      catch (\DomainException $error) {http_response_code(403);exit('Geen toegang tot deze contractactie.');}
      catch (\InvalidArgumentException $error) {http_response_code(400);exit('Controleer de contractgegevens en het bedrag.');}
      catch (\PDOException $error) {http_response_code(409);exit('Registratie niet opgeslagen; controleer nummer en actuele stand.');}
      header('Location: '.\Brebo\Office\Intake\OfficeMount::basePath().'/projecten/detail?id='.$projectId.'&tab='.(\Brebo\Office\Intake\OfficeMount::isTest()?'verkoop':'werkbegroting'),true,303);exit;
    }
    if ($action === 'save_scope_quantity') {
      // Legacy experimental input is disabled: building truth owns counts.
      http_response_code(403);
      exit('Handmatige hoeveelhedeninvoer is uitgeschakeld.');
    }
    if (in_array($action, ['link_housing_calculation', 'bulk_create_housing_scopes', 'create_housing_scope'], true)) {
      require_once dirname(__DIR__) . '/src/Project/OfficeHousingCalculationScopeWriter.php';
      if (!\Brebo\Office\Project\OfficeHousingCalculationScopeWriter::available()) {
        http_response_code(403);
        exit('Deelcalculaties voorbereiden en koppelen is nog niet beschikbaar.');
      }
      $scopeActorId = filter_var($operator->operatorId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
      if (!is_int($scopeActorId) || (string)$scopeActorId !== $operator->operatorId) {
        http_response_code(403);
        exit('Geen geldige projectbeheerder.');
      }
      $scopeRevision = $_POST['scope_revision'] ?? null;
      if (!is_string($scopeRevision) || !preg_match('/^[a-f0-9]{64}$/D', $scopeRevision)) {
        http_response_code(409);
        exit('Open de actuele projectpagina en controleer de woningtypen opnieuw.');
      }
      try {
        $writer = new \Brebo\Office\Project\OfficeHousingCalculationScopeWriter($db);
        if ($action === 'link_housing_calculation') {
          if (getenv('OFFICE_CALC_HOUSING_LINK_ENABLED') !== 'enabled') {
            http_response_code(403);
            exit('Calculatiekoppeling niet beschikbaar.');
          }
          $housingId = filter_var($_POST['housing_type_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
          $calcId = filter_var($_POST['calculation_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
          if (!is_int($housingId) || !is_int($calcId)) throw new \DomainException('Ongeldige koppeling.');
          $schema = $db->query(
            "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()
             AND table_name IN ('office_calc_calculations', 'office_calc_project_access', 'office_operator_accounts')"
          );
          if ((int) $schema->fetchColumn() !== 3) {
            http_response_code(503);
            exit('Calc-koppeling nog niet ingericht.');
          }
          require_once dirname(__DIR__) . '/src/Project/OfficeHousingCalculationLink.php';
          (new \Brebo\Office\Project\OfficeHousingCalculationLink($db))->link($projectId, $housingId, $calcId, $scopeActorId, $scopeRevision);
        } elseif ($action === 'bulk_create_housing_scopes') {
          $ids = $_POST['housing_type_ids'] ?? null;
          if (!is_array($ids) || count($ids) < 1 || count($ids) > 100) throw new \DomainException('Selecteer maximaal 100 woningtypen.');
          $unique = [];
          foreach ($ids as $rawId) {
            $id = filter_var($rawId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (!is_int($id)) throw new \DomainException('Ongeldig woningtype.');
            $unique[$id] = $id;
          }
          $writer->createMany($projectId, array_values($unique), $scopeActorId, $scopeRevision);
        } else {
          $housingTypeId = filter_var($_POST['housing_type_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
          if (!is_int($housingTypeId)) throw new \DomainException('Ongeldig woningtype.');
          $writer->create($projectId, $housingTypeId, $scopeActorId, $scopeRevision);
        }
      } catch (\Brebo\Office\Project\OfficeHousingScopeAccessDenied $error) {
        http_response_code(403);
        exit('Geen beheerrecht op dit project of deze calculatie.');
      } catch (\Brebo\Office\Project\OfficeHousingScopeConflict $error) {
        http_response_code(409);
        exit(htmlspecialchars($error->getMessage(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
      } catch (\DomainException|\InvalidArgumentException $error) {
        http_response_code(422);
        exit('Deelcalculatie niet gewijzigd: ' . htmlspecialchars($error->getMessage(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
      }
      header('Location: ' . \Brebo\Office\Intake\OfficeMount::basePath() . '/projecten/detail?id=' . $projectId . '&tab=gebouwen', true, 303);
      exit;
    }
    if ($action !== 'housing_type') {
      http_response_code(400);
      exit('Onbekende bewerking.');
    }
    $buildingId = filter_var($_POST['building_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $count = filter_var($_POST['dwelling_count'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100000]]);
    $code = $_POST['code'] ?? null;
    $name = $_POST['name'] ?? null;
    if (!is_int($buildingId) || !is_int($count) || !is_string($code) || !is_string($name)) {
      http_response_code(400);
      exit('Ongeldige invoer.');
    }
    require_once dirname(__DIR__) . '/src/Project/OfficeHousingTypeWriter.php';
    try {
      (new \Brebo\Office\Project\OfficeHousingTypeWriter($db))->assign($projectId, $buildingId, $code, $name, $count);
    } catch (\InvalidArgumentException|\DomainException $housingError) {
      http_response_code(422);
      exit('Woningtype niet opgeslagen: ' . htmlspecialchars($housingError->getMessage(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
    }
    header('Location: ' . (\Brebo\Office\Intake\OfficeMount::isTest() ? '/office-test/projecten/detail?id=' : '/office/projecten/detail?id=') . $projectId . '&tab=gebouwen', true, 303);
    exit;
  }
  // Buildings are scoped to the already authorized project, never to a user-supplied building ID.
  $buildingQuery = $db->prepare(
    'SELECT b.id, b.building_name AS name, b.street_address AS address_line, b.postal_code, b.city
     FROM office_project_buildings pb
     INNER JOIN office_buildings b ON b.id = pb.building_id
     WHERE pb.project_id = :project_id
     ORDER BY b.building_name, b.id LIMIT 100'
  );
  $buildingQuery->execute([':project_id' => $projectId]);
  $buildings = $buildingQuery->fetchAll(PDO::FETCH_ASSOC);
  // Housing types are optional until the reviewed test-only migration is applied.
  $housingTypes = null;
  $calculationScopes = null;
  $schemaCheck = $db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('office_housing_types', 'office_project_housing_types')");
  if ((int) $schemaCheck->fetchColumn() === 2) {
    $housingQuery = $db->prepare(
      'SELECT b.id AS building_id, b.building_name, ht.id AS housing_type_id, ht.code, ht.name, pht.dwelling_count, b.active AS building_active
       FROM office_project_housing_types pht
       INNER JOIN office_housing_types ht ON ht.id = pht.housing_type_id AND ht.building_id = pht.building_id
       INNER JOIN office_project_buildings pb ON pb.project_id = pht.project_id AND pb.building_id = pht.building_id
       INNER JOIN office_buildings b ON b.id = pb.building_id
       WHERE pht.project_id = :project_id ORDER BY b.building_name, ht.name LIMIT 200'
    );
    $housingQuery->execute([':project_id' => $projectId]);
    $housingTypes = $housingQuery->fetchAll(PDO::FETCH_ASSOC);
  }
  // Read the canonical building/housing snapshot; no duplicate Calc quantities.
  $calcBuildingTruth = null;
  if ($housingTypes !== null) {
    require_once dirname(__DIR__) . '/src/Project/OfficeCalcBuildingTruthReader.php';
    $calcBuildingTruth = (new \Brebo\Office\Project\OfficeCalcBuildingTruthReader($db))->forProject($projectId);
  }
  $dwellingTarget = null;
  $targetSchema = $db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'office_project_dwelling_targets'");
  if ((int) $targetSchema->fetchColumn() === 1) {
    $targetQuery = $db->prepare('SELECT expected_dwelling_count FROM office_project_dwelling_targets WHERE project_id = :project_id');
    $targetQuery->execute([':project_id' => $projectId]);
    $targetValue = $targetQuery->fetchColumn();
    if ($targetValue !== false) $dwellingTarget = (int) $targetValue;
  }
  $scopeSchema = $db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'office_project_calculation_scopes'");
  if ((int) $scopeSchema->fetchColumn() === 1) {
    $scopeQuery = $db->prepare(
      'SELECT id, scope_kind, scope_label, calc_calculation_id
       FROM office_project_calculation_scopes
       WHERE project_id = :project_id ORDER BY id LIMIT 200'
    );
    $scopeQuery->execute([':project_id' => $projectId]);
    $calculationScopes = $scopeQuery->fetchAll(PDO::FETCH_ASSOC);
  }
} catch (Throwable $exception) {
  // Keep details out of the HTTP response; log only class and source location.
  // Do not log exception messages: they may contain SQL or sensitive values.
  error_log('[BREBO_PROJECT_DATA] ' . get_class($exception)
    . ' at ' . basename($exception->getFile()) . ':' . $exception->getLine());
  http_response_code(503);
  exit('Projectgegevens tijdelijk niet beschikbaar.');
}
// Native project code/title may be NULL in existing Office-test records.
$escape = static fn(?string $value): string => htmlspecialchars($value ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$queryRouter = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) === '/index.php';
$homeUrl = \Brebo\Office\Intake\OfficeMount::isTest() ? \Brebo\Office\Intake\OfficeMount::route('home') : ($queryRouter ? '/index.php?office_route=home' : '/office/home');
header('Content-Type: text/html; charset=utf-8');
$csrfToken = $_COOKIE['office_project_csrf'] ?? null;
if (!is_string($csrfToken) || strlen($csrfToken) !== 64 || !ctype_xdigit($csrfToken)) {
  $csrfToken = bin2hex(random_bytes(32));
  setcookie('office_project_csrf', $csrfToken, ['path' => \Brebo\Office\Intake\OfficeMount::isTest() ? '/office-test' : '/office', 'secure' => true, 'httponly' => true, 'samesite' => 'Strict']);
}

$contractPriceHtml = '';
if (\Brebo\Office\Intake\OfficeMount::isTest() && getenv('OFFICE_QUOTATIONS_SCHEMA_VERIFIED') === 'enabled' && getenv('OFFICE_CALC_CRM_SCHEMA_VERIFIED') === 'enabled') {
  require_once dirname(__DIR__).'/src/Finance/OfficeFinanceAccess.php';
  $contractFinanceAccess = (new \Brebo\Office\Finance\OfficeFinanceAccess($db,(string)$operator->operatorId))->allows('read');
  if ($contractFinanceAccess) {
  try {
    require_once dirname(__DIR__).'/src/Quotation/OfficeProjectContractPriceReader.php';
    $contractPrice=(new \Brebo\Office\Quotation\OfficeProjectContractPriceReader($db))->read($projectId);
    if ($contractPrice !== null) {
      $contractPriceHtml='<div class="project-identity"><div><small>Geaccepteerde contractprijs excl. btw</small><strong>€ '
        .$escape(number_format(((float)$contractPrice['contract_amount_ex_vat_cents'])/100,2,',','.'))
        .'</strong></div><div><small>Bron</small><strong>Deal #'.(int)$contractPrice['deal_id'].' · offerte #'.(int)$contractPrice['quotation_id'].' · versie '.(int)$contractPrice['quotation_version']
        .'</strong></div><div><small>Actuele projectwaarde</small><strong>Meer- en minderwerk nog niet gekoppeld</strong></div></div>';
    }
  } catch (\Throwable $exception) {
    error_log('[BREBO_PROJECT_CONTRACT] '.get_class($exception));
    $contractPriceHtml='<p>Contractprijs niet beschikbaar; controle vereist.</p>';
  }
  }
}

$buildingHtml = '<section class="project-buildings-panel"><h2>Gekoppelde gebouwen</h2>';
if ($buildings === []) {
  $buildingHtml .= '<p>Er zijn nog geen gebouwen gekoppeld.</p>';
} else {
  $buildingHtml .= '<div class="project-building-list">';
  foreach ($buildings as $building) {
    $address = trim(implode(' ', array_filter([$building['address_line'] ?? '', $building['postal_code'] ?? '', $building['city'] ?? ''], static fn($part): bool => is_string($part) && $part !== '')));
    $buildingHtml .= '<article class="project-building-item"><strong><a href="' . $escape(\Brebo\Office\Intake\OfficeMount::basePath() . '/gebouwen?id=' . (int) $building['id']) . '">' . $escape((string) $building['name']) . '</a></strong>' . ($address !== '' ? ' — ' . $escape($address) : '') . '</article>';
  }
  $buildingHtml .= '</div>';
}
if ($canManage && \Brebo\Office\Intake\OfficeMount::isTest()) {
  // Selecting an existing active building is explicit; never duplicate building records.
  try {
    $availableBuildingQuery = $db->prepare(
      'SELECT id, building_name, street_address, postal_code, city FROM office_buildings ' .
      'WHERE active=1 AND id NOT IN (SELECT building_id FROM office_project_buildings WHERE project_id=?) ' .
      'ORDER BY building_name, id LIMIT 200'
    );
    $availableBuildingQuery->execute([$projectId]);
    $availableBuildings = $availableBuildingQuery->fetchAll(PDO::FETCH_ASSOC);
    if ($availableBuildings !== []) {
      $buildingHtml .= '<h3>Een bestaand gebouw koppelen</h3><form method="post">' .
        '<input type="hidden" name="building_link_action" value="link_existing_building">' .
        '<input type="hidden" name="csrf" value="'.$escape($csrfToken).'">' .
        '<label for="project-existing-building">Gebouw<select required name="building_id" id="project-existing-building">' .
        '<option value="">Kies een bestaand gebouw</option>';
      foreach ($availableBuildings as $candidate) {
        $address = trim(implode(' ', array_filter([
          $candidate['street_address'] ?? '', $candidate['postal_code'] ?? '', $candidate['city'] ?? ''
        ], static fn($part) => is_string($part) && trim($part) !== '')));
        $label = (string)$candidate['building_name'].($address !== '' ? ' — '.$address : '');
        $buildingHtml .= '<option value="'.(int)$candidate['id'].'">'.$escape($label).'</option>';
      }
      $buildingHtml .= '</select></label><button type="submit">Gebouw koppelen</button></form>';
    } else {
      $buildingHtml .= '<p>Geen ongekoppelde actieve gebouwen beschikbaar.</p>';
    }
  } catch (\Throwable $error) {
    error_log('Office project available buildings unavailable: '.get_class($error));
    $buildingHtml .= '<p>Gebouwselectie tijdelijk niet beschikbaar.</p>';
  }
}
$buildingHtml .= '</section>';
$formHtml = '';
if ($canManage && \Brebo\Office\Intake\OfficeMount::isTest()
    && getenv('OFFICE_HOUSING_TYPE_WRITE_ENABLED') === 'enabled'
    && $housingTypes !== null && $buildings !== []) {
  $formHtml = '<section class="project-buildings-panel"><h2>Woningtype toewijzen</h2>'
    . '<p>Leg het woningtype en het aantal woningen vast bij een bestaand projectgebouw.</p>'
    . '<form method="post"><input type="hidden" name="action" value="housing_type">'
    . '<input type="hidden" name="csrf" value="' . $escape($csrfToken) . '">'
    . '<label>Gebouw<select name="building_id" required>';
  foreach ($buildings as $building) {
    $formHtml .= '<option value="' . (int)$building['id'] . '">' . $escape((string)$building['name']) . '</option>';
  }
  $formHtml .= '</select></label>'
    . '<label>Woningtypecode<input name="code" maxlength="100" required placeholder="Bijv. TYPE-A"></label>'
    . '<label>Naam woningtype<input name="name" maxlength="255" required placeholder="Bijv. Appartement type A"></label>'
    . '<label>Aantal woningen<input type="number" name="dwelling_count" min="1" max="100000" required></label>'
    . '<button type="submit">Woningtype opslaan</button></form></section>';
}
$housingHtml = '<section class="project-buildings-panel"><h2>Woningtypen en deelcalculaties</h2>';
$scopeRevision = null;
$scopeActorId = filter_var($operator->operatorId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$scopeActionsRequested = $canManage && $housingTypes !== null && $calculationScopes !== null
  && is_int($scopeActorId) && (string)$scopeActorId === $operator->operatorId
  && getenv('OFFICE_HOUSING_TYPE_WRITE_ENABLED') === 'enabled'
  && \Brebo\Office\Intake\OfficeMount::isTest();
if ($scopeActionsRequested) {
  require_once dirname(__DIR__) . '/src/Project/OfficeHousingCalculationScopeWriter.php';
  if (\Brebo\Office\Project\OfficeHousingCalculationScopeWriter::available()) {
    try {
      $scopeRevision = (new \Brebo\Office\Project\OfficeHousingCalculationScopeWriter($db))->revision($projectId, $scopeActorId);
    } catch (\Throwable $error) {
      error_log('Office project housing scope actions unavailable: ' . get_class($error));
    }
  }
  if ($scopeRevision === null) $housingHtml .= '<p>Deelcalculaties voorbereiden en koppelen is tijdelijk niet beschikbaar.</p>';
}
$canPrepareScopes = $scopeRevision !== null;
$scopeHousingIds = [];
if ($calculationScopes !== null) {
  $scopeIdsQuery = $db->prepare(
    "SELECT housing_type_id, calc_calculation_id FROM office_project_calculation_scopes
     WHERE project_id = :project AND scope_kind = 'housing_type' AND housing_type_id IS NOT NULL"
  );
  $scopeIdsQuery->execute([':project' => $projectId]);
  foreach ($scopeIdsQuery->fetchAll(PDO::FETCH_ASSOC) as $existingScope) {
    $scopeHousingIds[(int) $existingScope['housing_type_id']] = $existingScope['calc_calculation_id'];
  }
}
if ($housingTypes === null) {
  $housingHtml .= '<p>Woningtypen worden beschikbaar na installatie van het gegevensmodel.</p>';
} elseif ($housingTypes === []) {
  $housingHtml .= '<p>Nog geen woningtypen aan dit project toegewezen.</p>';
} else {
  if ($canPrepareScopes) {
    $housingHtml .= '<form method="post"><input type="hidden" name="csrf" value="' . $escape($csrfToken ?? '') . '">'
      . '<input type="hidden" name="action" value="bulk_create_housing_scopes">'
      . '<input type="hidden" name="scope_revision" value="' . $escape($scopeRevision) . '">';
  }
  $housingHtml .= '<table><thead><tr>';
  if ($canPrepareScopes) $housingHtml .= '<th>Selecteer</th>';
  $housingHtml .= '<th>Gebouw</th><th>Woningtype</th><th>Woningen</th><th>Calculatiestatus</th></tr></thead><tbody>';
  foreach ($housingTypes as $type) {
    $id = (int) $type['housing_type_id'];
    $exists = array_key_exists($id, $scopeHousingIds);
    $linked = $exists && $scopeHousingIds[$id] !== null;
    $housingHtml .= '<tr>';
    if ($canPrepareScopes) {
      $housingHtml .= '<td><input type="checkbox" name="housing_type_ids[]" value="' . $id . '"' . ($exists || (int)$type['building_active'] !== 1 ? ' disabled' : '') . '></td>';
    }
    $housingHtml .= '<td>' . $escape((string) $type['building_name']) . '</td>'
      . '<td>' . $escape((string) $type['name']) . ' (' . $escape((string) $type['code']) . ')</td>'
      . '<td>' . (int) $type['dwelling_count'] . '</td>'
      . '<td>' . ((int)$type['building_active'] !== 1 ? 'Gebouw inactief' : ($linked ? 'Gekoppeld; openen nog niet beschikbaar' : ($exists ? 'Voorbereid' : 'Nog voorbereiden'))) . '</td></tr>';
  }
  $housingHtml .= '</tbody></table>';
  if ($canPrepareScopes) {
    $housingHtml .= '<button type="submit">Geselecteerde deelcalculaties voorbereiden</button></form>';
  }
}
$housingHtml .= '</section>';
$allocatedDwellings = $housingTypes === null ? null : array_sum(array_map(static fn(array $row): int => (int) $row['dwelling_count'], $housingTypes));
$totalsHtml = '<section class="project-buildings-panel"><h2>Woningenverdeling</h2>';
if ($allocatedDwellings === null) {
  $totalsHtml .= '<p>Woningtypen zijn nog niet beschikbaar.</p>';
} else {
  $totalsHtml .= '<p>Toegewezen aan woningtypen: <strong>' . $allocatedDwellings . '</strong> woningen.</p>';
  if ($dwellingTarget === null) {
    $totalsHtml .= '<p>Projecttotaal nog niet vastgelegd. Er wordt niets uit de projectnaam afgeleid.</p>';
  } else {
    $difference = $dwellingTarget - $allocatedDwellings;
    $totalsHtml .= '<p>Vastgelegd projecttotaal: <strong>' . $dwellingTarget . '</strong> woningen.</p>';
    $totalsHtml .= '<p>' . ($difference > 0 ? 'Nog niet toegewezen: ' . $difference : ($difference < 0 ? 'Te veel toegewezen: ' . abs($difference) : 'Verdeling compleet: alle woningen toegewezen.')) . '</p>';
  }
}
$totalsHtml .= '</section>';
$calcBuildingTruthHtml = '<h2>Gebouwgegevens voor Calc</h2>';
if ($calcBuildingTruth === null) {
  $calcBuildingTruthHtml .= '<p>Gebouw- en woningtypegegevens zijn nog niet beschikbaar.</p>';
} else {
  $calcBuildingTruthHtml .= '<p>Bron: Gebouwwaarheid. Aantallen worden niet in Calc ingevoerd.</p>';
  $calcBuildingTruthHtml .= '<p>Calculaties kunnen uitsluitend worden gekoppeld aan woningtypen van een gebouw dat aan dit project is toegewezen.</p>';
  $calcBuildingTruthHtml .= '<table><thead><tr><th>Gebouw</th><th>Woningtype</th><th>Aantal woningen</th></tr></thead><tbody>';
  foreach ($calcBuildingTruth['buildings'] as $calcBuilding) {
    if ($calcBuilding['housing_types'] === []) {
      $calcBuildingTruthHtml .= '<tr><td>' . $escape($calcBuilding['name']) . '</td><td>Nog niet gekoppeld</td><td>—</td></tr>';
    }
    foreach ($calcBuilding['housing_types'] as $calcType) {
      $calcBuildingTruthHtml .= '<tr><td>' . $escape($calcBuilding['name']) . '</td><td>' . $escape($calcType['name'])
        . ' (' . $escape($calcType['code']) . ')</td><td>' . $calcType['dwelling_count'] . '</td></tr>';
    }
  }
  $calcBuildingTruthHtml .= '</tbody></table><p>De technische Calc-koppeling wordt pas geactiveerd na controle van de autorisaties.</p>';
}
$calcLinkHtml = '';
$calcLinkSchemaReady = false;
if (\Brebo\Office\Intake\OfficeMount::isTest()
  && getenv('OFFICE_CALC_HOUSING_LINK_ENABLED') === 'enabled') {
  $requiredCalcTables = $db->query(
    "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()
     AND table_name IN ('office_calc_calculations', 'office_calc_project_access', 'office_operator_accounts')"
  );
  $calcLinkSchemaReady = (int) $requiredCalcTables->fetchColumn() === 3;
}
if ($calcLinkSchemaReady && $canPrepareScopes && \Brebo\Office\Intake\OfficeMount::isTest()
  && getenv('OFFICE_CALC_HOUSING_LINK_ENABLED') === 'enabled'
  && $housingTypes !== null && $calculationScopes !== null) {
  $authorizedCalcQuery = $db->prepare(
    'SELECT c.id FROM office_calc_calculations c
     INNER JOIN office_calc_project_access g
       ON g.calculation_id = c.id AND g.project_id = c.project_id
     INNER JOIN office_operator_accounts a ON a.id = g.operator_id
     WHERE c.project_id = :project AND g.operator_id = :operator AND g.permission = :calc_permission AND a.active = 1
       AND NOT EXISTS (SELECT 1 FROM office_project_calculation_scopes s
         WHERE s.calc_calculation_id = c.id)
     ORDER BY c.id LIMIT 200'
  );
  $authorizedCalcQuery->execute([':project' => $projectId, ':operator' => $operator->operatorId, ':calc_permission' => 'manage']);
  $authorizedCalcIds = $authorizedCalcQuery->fetchAll(PDO::FETCH_COLUMN);
  $calcLinkHtml = '<h3>Bestaande Calc-calculatie koppelen</h3>'
    . '<p>De woningaantallen blijven afkomstig uit Gebouwwaarheid.</p>'
    . '<form method="post"><input type="hidden" name="csrf" value="' . $escape($csrfToken) . '">'
    . '<input type="hidden" name="action" value="link_housing_calculation">'
    . '<input type="hidden" name="scope_revision" value="' . $escape($scopeRevision) . '">'
    . '<label>Woningtype <select name="housing_type_id" required>';
  $linkable = 0;
  foreach ($housingTypes as $type) {
    $housingId = (int) $type['housing_type_id'];
    if ((int)$type['building_active'] !== 1 || !array_key_exists($housingId, $scopeHousingIds) || $scopeHousingIds[$housingId] !== null) continue;
    $linkable++;
    $calcLinkHtml .= '<option value="' . $housingId . '">' . $escape((string) $type['name']) . '</option>';
  }
  $calcLinkHtml .= '</select></label><label>Bestaande Calc-calculatie <select name="calculation_id" required>';
  foreach ($authorizedCalcIds as $authorizedCalcId) {
    $calcLinkHtml .= '<option value="' . (int) $authorizedCalcId . '">Calculatie ' . (int) $authorizedCalcId . '</option>';
  }
  $calcLinkHtml .= '</select></label>';
  $calcLinkHtml .= $linkable > 0 && $authorizedCalcIds !== []
    ? '<button type="submit">Calculatie koppelen</button></form>'
    : '</form><p>Geen voorbereid woningtype of toegankelijke ongekoppelde Calc-calculatie beschikbaar.</p>';
}
// Launch links are derived from current Office authorization, never from a linked ID alone.
$launchIds = [];
if ($canManage && \Brebo\Office\Intake\OfficeMount::isTest()
    && getenv('OFFICE_CALC_ENABLED') === 'enabled'
    && getenv('OFFICE_CALC_LAUNCH_ENABLED') === 'enabled'
    && getenv('OFFICE_CALC_BROWSER_HANDOFF_ENABLED') === 'enabled'
    && getenv('OFFICE_CALC_SESSION_GRANTS_ENABLED') === 'enabled'
    && getenv('OFFICE_CALC_SAME_ORIGIN_PROXY_VERIFIED') === 'enabled'
    && is_array($calculationScopes)) {
  try {
    require_once dirname(__DIR__) . '/src/Calculation/OfficeCalcLaunchAccess.php';
    $launchAccess = new \Brebo\Office\Calculation\OfficeCalcLaunchAccess($db);
    foreach ($calculationScopes as $scope) {
      $calcId = filter_var($scope['calc_calculation_id'] ?? null, FILTER_VALIDATE_INT);
      if (!is_int($calcId) || $calcId <= 0) continue;
      $launchIds[$calcId] = true;
      if (!$launchAccess->canLaunch((int)$operator->operatorId, (int)$projectId, (int)$calcId)) {
        unset($launchIds[$calcId]);
      }
    }
  } catch (Throwable) {
    $launchIds = [];
  }
}
$calcOpenLink = static function (int $calcId) use ($launchIds, $projectId, $escape): string {
  if (!isset($launchIds[$calcId])) return 'Koppeling geregistreerd; openen nog niet beschikbaar';
  return '<a href="' . $escape('/office-test/calc-werkbank?project_id='
    . (int)$projectId . '&calculation_id=' . $calcId) . '">Openen in Calc</a>';
};
// Linked housing-type calculations use the same per-calculation authorization.
if (is_array($calculationScopes)) {
  $housingLaunchHtml = '<h3>Woningtypecalculaties</h3><ul>';
  $housingLaunchCount = 0;
  foreach ($calculationScopes as $scope) {
    if (($scope['scope_kind'] ?? '') !== 'housing_type') continue;
    $calcId = filter_var($scope['calc_calculation_id'] ?? null, FILTER_VALIDATE_INT);
    if (!is_int($calcId) || $calcId <= 0) continue;
    $housingLaunchCount++;
    $housingLaunchHtml .= '<li>' . $escape((string)($scope['scope_label'] ?? 'Woningtype'))
      . ': ' . $calcOpenLink($calcId) . '</li>';
  }
  $housingLaunchHtml .= '</ul>';
  if ($housingLaunchCount > 0) $housingHtml .= $housingLaunchHtml;
}
$scopeHtml = '<h2>Overige deelcalculaties</h2>';
if ($calculationScopes === null) {
  $scopeHtml .= '<p>Deelcalculaties worden beschikbaar na installatie van het gegevensmodel.</p>';
} elseif (array_filter($calculationScopes, static fn(array $scope): bool => $scope['scope_kind'] !== 'housing_type') === []) {
  $scopeHtml = '';
} else {
  $scopeNames = ['project' => 'Project', 'building' => 'Gebouw', 'facade' => 'Gevel', 'housing_type' => 'Woningtype'];
  $scopeHtml .= '<table><thead><tr><th>Onderdeel</th><th>Scope</th><th>Calculatiekoppeling</th></tr></thead><tbody>';
  foreach ($calculationScopes as $scope) {
    $kind = (string) $scope['scope_kind'];
    if ($kind === 'housing_type') continue;
    $scopeHtml .= '<tr><td>' . $escape((string) $scope['scope_label']) . '</td><td>' . $escape($scopeNames[$kind] ?? $kind) . '</td><td>' . ($scope['calc_calculation_id'] === null ? 'Nog niet gekoppeld' : $calcOpenLink((int)$scope['calc_calculation_id'])) . '</td></tr>';
  }
  $scopeHtml .= '</tbody></table>';
}
require_once dirname(__DIR__).'/src/Inzet/OfficeInzetCalendar.php';
$labourNow=new DateTimeImmutable('now',new DateTimeZone('Europe/Brussels'));
$labourMonday=\Brebo\Office\Inzet\OfficeInzetCalendar::monday((int)$labourNow->format('o'),(int)$labourNow->format('W'));
$labourYear=filter_var($_GET['year']??null,FILTER_VALIDATE_INT);
$labourWeek=filter_var($_GET['week']??null,FILTER_VALIDATE_INT);
if(is_int($labourYear)&&is_int($labourWeek)){
  try{$labourMonday=\Brebo\Office\Inzet\OfficeInzetCalendar::monday($labourYear,$labourWeek);}catch(InvalidArgumentException $ignored){}
}
$labourStart=$labourMonday->getTimestamp();$labourEnd=$labourMonday->modify('+7 days')->getTimestamp();
$inzetReviewUrl = '';
$inzetCanApprove = false;
$inzetHtml = '<section id="inzet-uren"><h2>Urencontrole · week '.$labourMonday->format('W / o').'</h2>';
if (!\Brebo\Office\Intake\OfficeMount::isTest()) {
  $inzetHtml .= '<p>Urencontrole wordt voorbereid in de testomgeving.</p>';
} else {
  try {
    require_once dirname(__DIR__) . '/src/Inzet/OnSitePresenceProjector.php';
    require_once dirname(__DIR__) . '/src/Inzet/OfficeInzetHoursOverview.php';
    require_once dirname(__DIR__) . '/src/Inzet/OnSiteOfficeZoneProjectAccess.php';
    require_once dirname(__DIR__) . '/src/Inzet/OfficeOnSiteReviewPresentation.php';
    $reviewPresentation = \Brebo\Office\Inzet\OfficeOnSiteReviewPresentation::class;
    $inzetOverview = (new \Brebo\Office\Inzet\OfficeInzetHoursOverview($db))->forProject($operator->operatorId, $projectId);
    if (!$inzetOverview['available']) {
      $inzetHtml .= '<p>OnSite-registraties zijn nog niet aangesloten.</p>';
    } else {
      $nativeEvidence = array_key_exists('active', $inzetOverview);
      $reviewAvailable = $nativeEvidence && getenv('OFFICE_TEST_PRESENCE_REVIEW_ENABLED') === 'enabled'
        && getenv('OFFICE_ONSITE_SCHEMA_VERIFIED') === 'enabled'
        && (new \Brebo\Office\Inzet\OnSiteOfficeZoneProjectAccess($db))->canManage($operator->operatorId, $projectId);
      $decisions = [];
      $decisionAvailable = false;
      if ($nativeEvidence) {
        try {
          $decisionQuery = $db->prepare("SELECT d.in_event_id,d.out_event_id,d.status,d.reviewed_seconds
              FROM office_onsite_hours_decisions d WHERE d.project_id=?
              AND EXISTS(SELECT 1 FROM office_project_memberships m JOIN office_operator_accounts a ON a.id=m.operator_id AND a.active=1
                  WHERE m.project_id=d.project_id AND m.operator_id=? AND m.permission IN ('read','manage')) LIMIT 10001");
          $decisionQuery->execute([$projectId,$operator->operatorId]);
          $decisionRows = $decisionQuery->fetchAll(PDO::FETCH_ASSOC);
          if(count($decisionRows)<=10000) {
            foreach($decisionRows as $decision) $decisions[$reviewPresentation::anchor($decision['in_event_id'],$decision['out_event_id'])]=$decision;
            $decisionAvailable=true;
          }
        } catch (Throwable $unavailable) { /* Never invent pending or approved status. */ }
      }
      if($reviewAvailable) $inzetReviewUrl='/office-test/inzet/onsite/uren-beoordelen?id='.(int)$projectId;
      $inzetCanApprove=$reviewAvailable && $decisionAvailable && getenv('OFFICE_TEST_ONSITE_HOURS_APPROVAL_ENABLED')==='enabled';
      if($inzetReviewUrl!=='') {
        $inzetHtml .= '<p><a class="project-hours-action" href="'.$escape($inzetReviewUrl.'&week='.$labourMonday->format('o-\WW')).'">'.($inzetCanApprove?'Uren beoordelen':'Aanwezigheid controleren').'</a></p>';
      }
      $inzetHtml .= '<p>Bruto aanwezigheid is geen goedgekeurde werktijd. '.($inzetCanApprove?'Beoordeel per registratie via de bestaande beveiligde urencontrole.':'Goedkeuren is voor dit account of deze omgeving niet beschikbaar.').'</p>';
      $inzetHtml .= '<table><thead><tr><th>Medewerker</th><th>In (lokaal)</th><th>Uit (lokaal)</th><th>Bruto (u:mm)</th><th>Goedgekeurd</th><th>Status</th><th>Actie</th></tr></thead><tbody>';
      $weekSessions=array_values(array_filter($inzetOverview['sessions'],static function(array $s)use($labourStart,$labourEnd):bool{
        return \Brebo\Office\Inzet\OfficeInzetCalendar::timestamp((string)$s['started_at'])<$labourEnd
          &&\Brebo\Office\Inzet\OfficeInzetCalendar::timestamp((string)$s['ended_at'])>$labourStart;
      }));
      $weekExceptions=array_values(array_filter($inzetOverview['exceptions'],static function(array $x)use($labourStart,$labourEnd,$labourNow):bool{
        if(!isset($x['occurred_at']))return true; // legacy/unassigned signal must not disappear
        $at=\Brebo\Office\Inzet\OfficeInzetCalendar::timestamp((string)$x['occurred_at']);
        if(($x['reason']??'')==='open_session'&&$at>=$labourNow->setTime(0,0)->getTimestamp()&&$at<=$labourNow->getTimestamp())return false;
        return $at<$labourEnd&&($at>=$labourStart||(($x['reason']??'')==='open_session'&&$labourNow->getTimestamp()>=$labourStart));
      }));
      foreach ($weekSessions as $session) {
        $seconds=(int)$session['duration_seconds'];
        $anomaly=$reviewPresentation::exception($seconds);
        $anchor=$reviewPresentation::anchor((string)$session['in_event_id'],(string)$session['out_event_id']);
        $decision=$decisions[$anchor]??null;
        $status=$decision['status']??null;
        $label=$status==='approved'?'Goedgekeurd':($status==='rejected'?'Afgekeurd':($anomaly?'Afwijking: ongeldige sessieduur':($decisionAvailable?'Te beoordelen':'Beoordelingsstatus onbekend')));
        $action='—';
        if($inzetReviewUrl!=='') {
          $canAct=$inzetCanApprove && $decision===null && (!$anomaly || getenv('OFFICE_TEST_ONSITE_REJECTION_SCHEMA_VERIFIED')==='enabled');
          $week=$reviewPresentation::week((string)$session['started_at'],(string)$session['ended_at']);
          $action='<a href="'.$escape($inzetReviewUrl.'&week='.$week.'#'.$anchor.($canAct?'-actie':'')).'">'.($canAct?($anomaly?'Afwijking beoordelen':'Beoordelen'):'Bekijken').'</a>';
        }
        $inzetHtml .= '<tr'.($anomaly?' class="project-hours-exception"':'').'><td>' . (int)$session['person_id'] . '</td><td><time datetime="'.$escape((string)$session['started_at']).'">' . $escape($reviewPresentation::local((string)$session['started_at'])->format('d-m-Y H:i'))
          . '</time></td><td><time datetime="'.$escape((string)$session['ended_at']).'">' . $escape($reviewPresentation::local((string)$session['ended_at'])->format('d-m-Y H:i')) . '</time></td><td>'
          . $escape($reviewPresentation::duration($seconds))
          . '</td><td>'.($status==='approved'?$escape($reviewPresentation::duration((int)$decision['reviewed_seconds'])):($status==='rejected'?'0:00':'—')).'</td><td>'.$escape($label).'</td><td>'.$action.'</td></tr>';
      }
      if ($weekSessions === []) $inzetHtml .= '<tr><td colspan="7">Nog geen complete aanwezigheidssessies.</td></tr>';
      $inzetHtml .= '</tbody></table><h3>Afwijkingen</h3>';
      $longSessions=count(array_filter($weekSessions,static fn(array $session):bool=>$reviewPresentation::exception((int)$session['duration_seconds'])));
      if($longSessions>0) $inzetHtml.='<p class="project-hours-exception">! '.$longSessions.' ongeldige sessieduur/-duren. Geen normale goedkeuring mogelijk; beoordeel de oorspronkelijke registratie afzonderlijk.</p>';
      if ($weekExceptions === []) {
        if($longSessions===0)$inzetHtml .= '<p>Geen afwijkingen geregistreerd.</p>';
      } else {
        $inzetHtml .= '<table><thead><tr><th>Medewerker</th><th>Gebeurtenis</th><th>Afwijking</th></tr></thead><tbody>';
        foreach ($weekExceptions as $exception) {
          $inzetHtml .= '<tr><td>' . (int)$exception['person_id'] . '</td><td>'
            . $escape((string)$exception['event_id']) . '</td><td>'
            . $escape((string)$exception['reason']) . '</td></tr>';
        }
        $inzetHtml .= '</tbody></table>';
      }
    }
  } catch (Throwable $inzetException) {
    $inzetHtml .= '<p>Urenoverzicht tijdelijk niet beschikbaar; overige projectgegevens blijven toegankelijk.</p>';
  }
}
$inzetHtml .= '</section>';
// Project dossier orientation only: links target sections already rendered below.
// One dossier navigation: select a real view, not anchors into a long page.
$tabs = ['overzicht' => 'Overzicht', 'gebouwen' => 'Gebouwen', 'werkvoorbereiding' => 'Werkvoorbereiding', 'uitvoering' => 'Uitvoering', 'arbeid-inzet' => 'Arbeid & Inzet', 'werkbegroting' => 'Werkbegroting'];
require_once dirname(__DIR__) . '/src/Project/OfficeProjectWorkspace.php';
$simpleWorkspace = \Brebo\Office\Intake\OfficeMount::isTest();
if (\Brebo\Office\Intake\OfficeMount::isTest() && getenv('OFFICE_TEST_WBS_RBS_ENABLED') === 'enabled') $tabs['wbs-rbs'] = 'WBS / RBS';
if (\Brebo\Office\Intake\OfficeMount::isTest() && getenv('OFFICE_TEST_PROJECT_PLANNING_ENABLED') === 'enabled') $tabs['planning'] = 'Planning';
if (\Brebo\Office\Intake\OfficeMount::isTest() && getenv('OFFICE_TEST_GOVERNANCE_ENABLED') === 'enabled' && getenv('OFFICE_TEST_GOVERNANCE_SCHEMA_VERIFIED') === 'enabled') $tabs['oplevering'] = 'Oplevering';
if ($simpleWorkspace) {
  $tabs += ['wbs-rbs'=>'Werkpakketten','planning'=>'Planning','oplevering'=>'Oplevering','extra-werk'=>'Extra werk','inkoop'=>'Inkoop','verkoop'=>'Verkoop','dossier'=>'Dossier','vgm'=>'VGM'];
}
$activeTab = is_string($_GET['tab'] ?? null) ? $_GET['tab'] : 'overzicht';
if ($simpleWorkspace) $activeTab = \Brebo\Office\Project\OfficeProjectWorkspace::resolve($activeTab);
// Legacy financial links now resolve to the single Werkbegroting view.
if ($activeTab === 'financieel') $activeTab = 'werkbegroting';
if (!array_key_exists($activeTab, $tabs)) $activeTab = 'overzicht';
$projectUrl = \Brebo\Office\Intake\OfficeMount::basePath() . '/projecten/detail?id=' . (int) $projectId;
require_once dirname(__DIR__) . '/src/Intake/OfficeNavigation.php';
$workTools = '';
$packageReleaseLink = '';
$onsiteReportsLink = '';
$dossierNav = '<nav class="office-dossier-nav" aria-label="Projectdossier onderdelen">';
foreach ($tabs as $key => $label) {
  $dossierNav .= '<a ' . ($activeTab === $key ? 'aria-current="page" ' : '') . 'href="' . $escape($projectUrl . '&tab=' . $key) . '">' . $escape($label) . '</a>';
}
if (\Brebo\Office\Intake\OfficeMount::isTest()
    && getenv('OFFICE_NATIVE_PROJECTS_ENABLED')==='enabled'
    && getenv('OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED')==='enabled'
    && getenv('OFFICE_TEST_PROJECTMANAGER_ENABLED')==='enabled'
    && \Brebo\Office\Intake\OfficeNavigation::routeAvailable('/office-test/projecten/projectmanager')) {
  $managerLink = '<a href="/office-test/projecten/projectmanager?id='.(int)$projectId.'">Projectmanager</a>';
  $workTools .= $managerLink;
  $dossierNav .= $managerLink;
}
if ($canManage && \Brebo\Office\Intake\OfficeMount::isTest()
    && getenv('OFFICE_TEST_ONSITE_WORKPACKAGES_ENABLED')==='enabled'
    && getenv('OFFICE_TEST_ONSITE_WORKPACKAGES_SCHEMA_VERIFIED')==='enabled'
    && getenv('OFFICE_ONSITE_SCHEMA_VERIFIED')==='enabled'
    && \Brebo\Office\Intake\OfficeNavigation::routeAvailable('/office-test/projecten/werkpakketten')) {
  $packageReleaseLink = '<a href="/office-test/projecten/werkpakketten?id='.(int)$projectId.'">Vrijgeven aan OnSite</a>';
  $dossierNav .= '<a href="/office-test/projecten/werkpakketten?id='.(int)$projectId.'">Werkpakketten</a>';
}
require_once dirname(__DIR__).'/src/Inzet/OnSiteProjectReportRuntime.php';
$canManageTestReports = $canManage && \Brebo\Office\Intake\OfficeMount::isTest();
$onsiteReportsAvailable = $canManageTestReports
    && \Brebo\Office\Inzet\OnSiteProjectReportRuntime::enabled()
    && \Brebo\Office\Inzet\OnSiteProjectReportRuntime::correctHost()
    && \Brebo\Office\Intake\OfficeNavigation::routeAvailable('/office-test/projecten/onsite-meldingen');
if ($onsiteReportsAvailable) {
  $onsiteReportsLink = '<a href="/office-test/projecten/onsite-meldingen?id='.(int)$projectId.'">OnSite-meldingen</a>';
  if (!$simpleWorkspace) $dossierNav .= $onsiteReportsLink;
}
$dossierNav .= '</nav>';
if ($simpleWorkspace) {
  $dossierNav = \Brebo\Office\Project\OfficeProjectWorkspace::navigation($projectUrl, $activeTab, $tabs);
  if ($activeTab === 'uitvoering' && $workTools !== '') {
    $dossierNav .= '<nav class="project-tool-links" aria-label="Werkinstrumenten">'.$workTools.'</nav>';
  }
}
$dossierToolLinks = '';
$reportLinks = '';
$processFormLink = '';
$qualityToolLink = '';
if (\Brebo\Office\Intake\OfficeMount::isTest() && \Brebo\Office\Intake\OfficeNavigation::reportStudioVisible()) {
  $reportLinks = '<a href="'.$escape('/office-test/rapportagestudio?context=project&id='.$projectId).'">Rapportagestudio</a>';
  if (!$simpleWorkspace) $dossierToolLinks .= $reportLinks;
}
if (\Brebo\Office\Intake\OfficeMount::isTest()
    && getenv('OFFICE_TEST_PROCESS_FORMS_CATALOG_ENABLED') === 'enabled'
    && \Brebo\Office\Intake\OfficeNavigation::routeAvailable('/office-test/procesformulieren')) {
  $processFormLink = '<a href="'.$escape(\Brebo\Office\Intake\OfficeMount::basePath().'/procesformulieren?project_id='.(int)$projectId).'">Procesformulieren</a>';
  $dossierToolLinks .= $processFormLink;
}
if (\Brebo\Office\Intake\OfficeMount::isTest()
    && getenv('OFFICE_TEST_GOVERNANCE_ENABLED')==='enabled'
    && getenv('OFFICE_TEST_GOVERNANCE_SCHEMA_VERIFIED')==='enabled') {
  foreach (($simpleWorkspace ? ['kwaliteit'=>'Kwaliteit'] : ['kwaliteit'=>'Kwaliteit','risicos'=>'Risico’s','inkoop'=>'Inkoop']) as $route=>$label) {
    if (\Brebo\Office\Intake\OfficeNavigation::routeAvailable('/office-test/'.$route)) {
      $toolLink='<a href="/office-test/'.$route.'?project_id='.(int)$projectId.'">'.$label.'</a>';
      $dossierToolLinks.=$toolLink;
      if ($route==='kwaliteit') $qualityToolLink=$toolLink;
    }
  }
}
$dossierTools = $dossierToolLinks==='' ? '' : '<details class="project-dossier-tools"><summary>Meer onderdelen</summary><nav class="project-tool-links" aria-label="Aanvullende projectonderdelen">'.$dossierToolLinks.'</nav></details>';
$inspectionActions = '';
if (\Brebo\Office\Intake\OfficeMount::isTest()
    && getenv('OFFICE_TEST_INSPECTION_UI_ENABLED') === 'enabled'
    && getenv('OFFICE_TEST_INSPECTION_SCHEMA_VERIFIED') === 'enabled') {
  $inspectionLinks='';
  if (\Brebo\Office\Intake\OfficeNavigation::routeAvailable('/office-test/inspecties')) $inspectionLinks.='<a href="/office-test/inspecties?project_id='.(int)$projectId.'">Inspecties</a>';
  if ($canManage && \Brebo\Office\Intake\OfficeNavigation::routeAvailable('/office-test/inspectie')) $inspectionLinks.='<a href="/office-test/inspectie?project_id='.(int)$projectId.'">Nieuwe inspectie</a>';
  if ($inspectionLinks!=='') $inspectionActions='<div class="project-related-actions">'.$inspectionLinks.'</div>';
}
$projectBuildingContext = '';
if (\Brebo\Office\Intake\OfficeMount::isTest()) {
  // Reuse only the buildings from the authorized project query; no global register lookup.
  $projectBuildingContext = '<div class="project-building-context" aria-label="Gebouwen bij dit project"><strong>'.(count($buildings)===1?'Gebouw':'Gebouwen ('.count($buildings).')').'</strong>';
  if ($buildings===[]) {
    $projectBuildingContext.='<span>Nog geen gebouw gekoppeld.</span>';
  } else {
    foreach (array_slice($buildings,0,2) as $contextBuilding) {
      $buildingName=$escape((string)$contextBuilding['name']);
      $buildingLink=\Brebo\Office\Intake\OfficeNavigation::routeAvailable('/office-test/gebouwen')
        ? '<a href="/office-test/gebouwen?id='.(int)$contextBuilding['id'].'">'.$buildingName.'</a>' : $buildingName;
      $address=trim(implode(' ',array_filter([$contextBuilding['address_line']??'',$contextBuilding['postal_code']??'',$contextBuilding['city']??''],static fn($part):bool=>is_string($part)&&$part!=='')));
      $projectBuildingContext.='<span>'.$buildingLink.($address!==''?' <small>'.$escape($address).'</small>':'').'</span>';
    }
  }
  $projectBuildingContext.='<a class="project-building-context-action" href="'.$escape($projectUrl.'&tab=gebouwen').'">'.($buildings===[]&&$canManage?'Gebouw koppelen':'Alle gebouwen bekijken').'</a></div>';
}
// Read-only quantity preview: existing canonical housing scopes, never Calc price writes.
$housingQuantityHtml = '';
if ($activeTab === 'werkvoorbereiding' && \Brebo\Office\Intake\OfficeMount::isTest()
    && $housingTypes !== null && $calculationScopes !== null) {
  try {
    $quantitySchema = $db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'office_scope_quantity_lines'");
    if ((int)$quantitySchema->fetchColumn() === 1) {
      require_once dirname(__DIR__) . '/src/Project/OfficeCalcHousingQuantityReader.php';
      $quantityPreview = (new \Brebo\Office\Project\OfficeCalcHousingQuantityReader($db))->forProject($projectId);
      $housingQuantityHtml = '<section><h3>Onderdelen per woningtype</h3><p>Hoeveelheden per woning vanuit de gebouwinventarisatie; geen automatische prijswijzigingen.</p>';
      foreach ($quantityPreview['scopes'] as $quantityScope) {
        $housingQuantityHtml .= '<h4>' . $escape($quantityScope['housing_name']) . ' (' . $escape($quantityScope['housing_code']) . ')</h4>'
          . '<p>Woningen: ' . (int)$quantityScope['dwelling_count'] . ' · '
          . ($quantityScope['calculation_id'] === null ? 'Calculatie nog niet gekoppeld' : $calcOpenLink((int)$quantityScope['calculation_id'])) . '</p>';
        if ($quantityScope['lines'] === []) {
          $housingQuantityHtml .= '<p>Nog geen onderdelenregels geïnventariseerd.</p>';
          continue;
        }
        $housingQuantityHtml .= '<table><thead><tr><th>Code</th><th>Onderdeel</th><th>Eenheid</th><th>Per woning</th></tr></thead><tbody>';
        foreach ($quantityScope['lines'] as $quantityLine) {
          $housingQuantityHtml .= '<tr><td>' . $escape($quantityLine['code']) . '</td><td>'
            . $escape($quantityLine['description']) . '</td><td>' . $escape($quantityLine['unit'])
            . '</td><td>' . $escape($quantityLine['quantity_per_dwelling']) . '</td></tr>';
        }
        $housingQuantityHtml .= '</tbody></table>';
      }
      if ($quantityPreview['scopes'] === []) $housingQuantityHtml .= '<p>Nog geen woningtype-deelcalculaties voorbereid.</p>';
      $housingQuantityHtml .= '</section>';
    }
  } catch (\Throwable $quantityPreviewError) {
    $housingQuantityHtml = '<section><h3>Onderdelen per woningtype</h3><p>Onderdelenoverzicht tijdelijk niet beschikbaar.</p></section>';
  }
}
$workbenchHtml = '<div id="project-werkbank"><h2>Werkvoorbereiding</h2>'
  . $calcBuildingTruthHtml . $calcLinkHtml . $housingQuantityHtml . $scopeHtml
  . '</div>'
;
$preparationDetails = '';
if ($simpleWorkspace && $activeTab === 'werkvoorbereiding') {
  $preparationDetails = $workbenchHtml;
  $workbenchHtml = '<section class="project-panel"><h2>Kickstart</h2><p>Maak het project startklaar met de bestaande opdracht, gebouwen, planning, werkbegroting en startvrijgave.</p>';
  if (getenv('OFFICE_TEST_PROJECT_KICKSTART_ENABLED') !== 'enabled') {
    $workbenchHtml .= '<p>Startdossier is nog niet geactiveerd.</p>';
  }
  $workbenchHtml .= '<p><a href="'.$escape($projectUrl.'&tab=dossier&category=werkplan').'">Werkplan in projectdossier</a></p>'
    .'<h3>Personeelsinzet</h3><p><a href="'.$escape(\Brebo\Office\Intake\OfficeMount::basePath().'/inzet/projectkaart?id='.(int)$projectId).'">Projectteam en inzet instellen</a> · <a href="'.$escape($projectUrl.'&tab=arbeid-inzet').'">Arbeidsplanning en uren bekijken</a></p></section>';
}
// The native project controller owns the complete authenticated kickstart flow.
// Render controls only after project ACL, schema and CSRF validation; no V2 mount.
if ($activeTab === 'werkvoorbereiding'
  && \Brebo\Office\Intake\OfficeMount::isTest()
  && getenv('OFFICE_TEST_PROJECT_KICKSTART_ENABLED') === 'enabled') {
  try {
    $kickstartTables = $db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('office_project_start_dossiers','office_project_start_approvals','office_project_start_events','office_project_start_questions')");
    if ((int)$kickstartTables->fetchColumn() !== 4) {
      $workbenchHtml .= '<section class="office-kickstart-panel"><h3>Startdossier &amp; Kickstart</h3><p>Startdossier nog niet geïnstalleerd.</p></section>';
    } else {
      require_once dirname(__DIR__).'/src/Project/OfficeProjectKickstartReadModel.php';
      require_once dirname(__DIR__).'/src/Project/OfficeProjectKickstartView.php';
      $kickstart = (new \Brebo\Office\Project\OfficeProjectKickstartReadModel($db))->forAuthorizedScope((int)$projectId, 'project', 0);
      $kickstartAction = \Brebo\Office\Intake\OfficeMount::basePath().'/projecten/detail?id='.(int)$projectId.'&tab=werkvoorbereiding';
      $kickstartCsrfValid = is_string($csrfToken) && strlen($csrfToken) === 64 && ctype_xdigit($csrfToken);
      if ($kickstart === null) {
        $workbenchHtml .= '<section class="office-kickstart-panel"><h3>Startdossier &amp; Kickstart</h3><p>Voor dit project is nog geen startdossier aangemaakt.</p>';
        if (!$canManage) {
          // Do not bypass project ACL or silently hide the reason a form is unavailable.
          $workbenchHtml .= '<p role="status">Startdossier aanmaken is alleen beschikbaar voor een bevoegde projectbeheerder. Laat de projectleider of beheerder uw projectrechten controleren.</p>';
        } elseif (!$kickstartCsrfValid) {
          $workbenchHtml .= '<p role="alert">De formulierbeveiliging is niet beschikbaar. Vernieuw de pagina en probeer het opnieuw.</p>';
        } else {
          $workbenchHtml .= '<form method="post" action="'.$escape($kickstartAction).'">'
            .'<input type="hidden" name="csrf_token" value="'.$escape($csrfToken).'">'
            .'<input type="hidden" name="kickstart_action" value="create_dossier">'
            .'<button type="submit">Als projectleider startdossier aanmaken</button></form>';
        }
        $workbenchHtml .= '</section>';
      } else {
        $workbenchHtml .= \Brebo\Office\Project\OfficeProjectKickstartView::render(
          $kickstart, $kickstart['questions'], $kickstart['approvals']
        );
        if ($canManage && $kickstartCsrfValid) {
          require_once dirname(__DIR__).'/src/Project/OfficeProjectKickstartFormView.php';
          $workbenchHtml .= \Brebo\Office\Project\OfficeProjectKickstartFormView::render(
            $kickstart, $kickstartAction, $csrfToken, true,
            (int)$kickstart['project_leader_user_id'] === (int)$operator->operatorId,
            ((string)$kickstart['status'] === 'awaiting_first_approval' && (int)$kickstart['project_leader_user_id'] === (int)$operator->operatorId)
              || ((string)$kickstart['status'] === 'awaiting_second_approval' && (int)$kickstart['project_leader_user_id'] !== (int)$operator->operatorId)
          );
        }
      }
    }
  } catch (\Throwable $kickstartError) {
    $workbenchHtml .= '<section class="office-kickstart-panel"><h3>Startdossier &amp; Kickstart</h3><p>Startdossier tijdelijk niet beschikbaar.</p></section>';
  }
}

if ($preparationDetails !== '') {
  $workbenchHtml .= '<details class="project-dossier-tools"><summary>Technische werkvoorbereiding</summary>'.$preparationDetails.'</details>';
}

$executionHtml = '<div id="project-uitvoering"><h2>Uitvoering</h2>'
  . '<p>Uitvoeringsvoortgang, kwaliteit en projectacties. Personeelsplanning en urencontrole staan onder Arbeid &amp; Inzet.</p>'
  . '</div>'
;
// Existing authorized project planning, read-only.
if ($activeTab === 'uitvoering' && \Brebo\Office\Intake\OfficeMount::isTest()) {
  $executionHtml .= '<section class="project-panel"><h3>Projectplanning</h3>';
  try {
    require_once dirname(__DIR__).'/src/Project/OfficeProjectPlanReader.php';
    $planned = \Brebo\Office\Project\OfficeProjectPlanReader::enrich($db, [['id'=>(int)$projectId]]);
    $items = $planned[0]['plan_items'] ?? [];
    if ($items === []) {
      $executionHtml .= '<p>Geen planningsregels beschikbaar.</p>';
    } else {
      $executionHtml .= '<table><thead><tr><th>Onderdeel</th><th>Geplande start</th><th>Gepland gereed</th><th>Planningstatus</th><th>Aandachtspunt</th></tr></thead><tbody>';
      foreach ($items as $item) {
        $executionHtml .= '<tr>';
        foreach (['title','planned_start','planned_end','status','critical_note'] as $field) {
          $executionHtml .= '<td>'.$escape((string)($item[$field] ?? '')).'</td>';
        }
        $executionHtml .= '</tr>';
      }
      $executionHtml .= '</tbody></table>';
    }
  } catch (\Throwable $planError) {
    error_log('Office execution planning unavailable: '.get_class($planError));
    $executionHtml .= '<p>Projectplanning tijdelijk niet beschikbaar.</p>';
  }
  $executionHtml .= '</section>';
  if (getenv('OFFICE_TEST_PROJECT_PLANNING_ENABLED')==='enabled') {
    $executionHtml .= '<section class="project-panel"><h3>Werkelijke voortgang</h3>';
    if (($_GET['progress_saved']??'')==='1') $executionHtml.='<p role="status">Voortgang opgeslagen.</p>';
    try {
      $progressQuery=$db->prepare("SELECT a.id,a.code,a.title,a.status,a.revision,e.after_json
        FROM office_project_plan_activities a
        LEFT JOIN office_project_plan_events e ON e.project_id=a.project_id AND e.activity_id=a.id AND e.revision_after=a.revision AND e.event_type='progress_recorded'
        WHERE a.project_id=? AND a.status IN ('planned','ready','in_progress','done') ORDER BY a.code,a.id LIMIT 201");
      $progressQuery->execute([(int)$projectId]);
      $progressRows=$progressQuery->fetchAll(PDO::FETCH_ASSOC);
      if ($progressRows===[]) $executionHtml.='<p>Geen vastgestelde activiteiten beschikbaar. Concepten worden hier niet gewijzigd.</p>';
      foreach(array_slice($progressRows,0,200) as $row) {
        $evidence=$row['after_json']===null?[]:json_decode((string)$row['after_json'],true,512,JSON_THROW_ON_ERROR);
        $percent=$evidence['progress_percent']??null;
        $executionHtml.='<article class="project-dossier-entry"><div><strong>'.$escape($row['code'].' '.$row['title']).'</strong><p>'.($percent===null?'Voortgang niet vastgesteld':$escape((string)$percent).'% · '.$escape($evidence['observed_at']??'')).'</p></div>';
        if ($canManage && $row['status']!=='done') {
          $executionHtml.='<details><summary>Voortgang bijwerken</summary><form method="post" class="office-dossier-form" action="'.$escape($projectUrl.'&tab=uitvoering').'"><input type="hidden" name="csrf" value="'.$escape($csrfToken).'"><input type="hidden" name="planning_action" value="record_progress"><input type="hidden" name="activity_id" value="'.(int)$row['id'].'"><input type="hidden" name="revision" value="'.(int)$row['revision'].'"><label>Werkelijk voltooid (%) <input type="number" name="progress_percent" min="0" max="100" required value="'.($percent===null?'':(int)$percent).'"></label><label>Toelichting <textarea name="progress_note" maxlength="2000" required></textarea></label><p>100% sluit deze activiteit als gereed; dit is geen kwaliteits- of opleveringsgoedkeuring.</p><button type="submit">Voortgang opslaan</button></form></details>';
        }
        $executionHtml.='</article>';
      }
      if(count($progressRows)>200)$executionHtml.='<p>Maximaal 200 activiteiten getoond.</p>';
    } catch (\Throwable $error) {
      error_log('Office execution progress unavailable: '.$error::class);
      $executionHtml.='<p>Voortgang tijdelijk niet beschikbaar.</p>';
    }
    $executionHtml.='</section>';
  }
}
$handoverHtml = '';
if ($activeTab === 'oplevering' && (getenv('OFFICE_TEST_GOVERNANCE_ENABLED') !== 'enabled' || getenv('OFFICE_TEST_GOVERNANCE_SCHEMA_VERIFIED') !== 'enabled')) {
  $handoverHtml='<section class="project-panel"><h2>Oplevering</h2><p>Opleveringsregister nog niet geactiveerd.</p></section>';
} elseif ($activeTab === 'oplevering') {
  $handoverHtml = '<section class="project-panel project-handover-panel"><div class="project-section-heading"><div><h2>Oplevering</h2><p class="project-muted">Restpunten, controles en opleverrapportages per gebouw.</p></div><span class="project-workspace-status">Definitieve vrijgave niet aangesloten</span></div>';
  $reportListReady=false;
  $savedReports=[];
  try {
    $reportQuery = $db->prepare('SELECT id, title, status, created_at FROM office_project_handover_reports WHERE project_id=? ORDER BY id DESC LIMIT 50');
    $reportQuery->execute([$projectId]);
    $savedReports=$reportQuery->fetchAll(PDO::FETCH_ASSOC);
    $reportListReady=true;
  } catch (\PDOException $reportListError) {
    error_log('Office handover report register unavailable: '.$reportListError::class);
  }
  if ($reportListReady && \Brebo\Office\Intake\OfficeMount::isTest() && $canManage && ($_GET['handover_action'] ?? '') === 'new') {
    $handoverHtml .= '<section class="project-panel"><h3>Nieuwe opleverrapportage</h3>'
      . '<form method="post" action="'.$escape($projectUrl.'&tab=oplevering').'">'
      . '<input type="hidden" name="handover_action" value="create">'
      . '<input type="hidden" name="csrf" value="'.$escape($csrfToken).'">'
      . '<label>Titel <input name="handover_title" maxlength="180" required></label>'
      . '<label>Toelichting <textarea name="handover_notes" maxlength="5000"></textarea></label>'
      . '<button type="submit">Concept opslaan</button></form>'
      . '<p><a href="'.$escape($projectUrl.'&tab=oplevering').'">Annuleren</a></p></section>';
  } elseif ($reportListReady && \Brebo\Office\Intake\OfficeMount::isTest() && $canManage) {
    $handoverHtml .= '<div class="project-handover-actions"><a class="project-workspace-action" href="'.$escape($projectUrl.'&tab=oplevering&handover_action=new').'">+ Rapportage toevoegen</a></div>';
  }
  if ($reportListReady && ($_GET['handover_saved'] ?? '') === '1') {
    $handoverHtml .= '<p role="status">Concept-opleverrapportage opgeslagen.</p>';
  }
  $handoverReportListHtml='<div class="project-handover-report-list"><h3>Opleverrapportages</h3>';
  if (!$reportListReady) {
    $handoverReportListHtml.='<p class="project-muted" role="status">Rapportageregister nog niet beschikbaar. Beheer moet de testmigratie controleren.</p>';
  } elseif ($savedReports===[]) {
    $handoverReportListHtml.='<p class="project-muted">Nog geen opleverrapportages opgesteld.</p>';
  } else {
    $handoverReportListHtml.='<ul>';
    foreach ($savedReports as $savedReport) {
      $handoverReportListHtml .= '<li>'.$escape((string)$savedReport['title']).' — '.$escape((string)$savedReport['status']).' — '.$escape((string)$savedReport['created_at']).'</li>';
    }
    $handoverReportListHtml.='</ul>';
  }
  $handoverReportListHtml.='</div>';
  try {
    require_once dirname(__DIR__).'/src/Governance/bootstrap.php';
    $store = new \Brebo\Office\Governance\Infrastructure\PdoOfficeGovernanceStore($db);
    $contexts = $store->contexts((string)$operator->operatorId, 'quality');
    $total = $open = $review = $accepted = $blocking = 0;
    $rows = '';
    $handoverBuildingLinks = '';
    $hasHandoverContext = false;
    $dwellingOverview = '';
    $labels = ['open'=>'Open','deviation'=>'Afwijking','recheck'=>'Hercontrole','accepted'=>'Akkoord'];
    foreach ($contexts as $context) {
      if ((int)$context['project_id'] !== (int)$projectId) continue;
      $building = (int)$context['building_id'];
      $url = '/office-test/kwaliteit?project_id='.(int)$projectId.'&building_id='.$building;
      $hasHandoverContext=true;
      if ($canManage && $store->allowed((string)$operator->operatorId,'quality','write',(int)$projectId,$building)) {
        $handoverBuildingLinks .= '<a class="project-workspace-action" href="'.$escape($url.'&record_kind=restpunt').'">+ Restpunt · '.$escape((string)$context['building_name']).'</a>';
      }
      $dwellingStats=[];
      if (getenv('OFFICE_TEST_BUILDING_DWELLINGS_SCHEMA_VERIFIED')==='enabled') {
        $q=$db->prepare('SELECT id,dwelling_code,house_number,active FROM office_building_dwellings WHERE building_id=? ORDER BY dwelling_code,id');
        $q->execute([$building]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $d) $dwellingStats[(int)$d['id']]=['label'=>$d['dwelling_code'].' · '.$d['house_number'].($d['active']?'':' (inactief)'),'open'=>0,'review'=>0,'accepted'=>0,'blocking'=>0];
      }
      $dwellingStats[0]=['label'=>'Zonder bekende woning','open'=>0,'review'=>0,'accepted'=>0,'blocking'=>0];
      foreach ($store->listing((string)$operator->operatorId, 'quality', (int)$projectId, $building) as $record) {
        if (($record['payload']['record_kind'] ?? 'quality') !== 'restpunt') continue;
        $total++;
        $status = (string)$record['status'];
        $payload = $record['payload'];
        if ($status === 'accepted') $accepted++;
        elseif ($status === 'recheck') $review++;
        else $open++;
        $blocked = $status !== 'accepted' && !empty($payload['blocks_release']);
        if ($blocked) $blocking++;
        $did=(int)($payload['dwelling_id']??0);
        $bucket=isset($dwellingStats[$did])?$did:0;
        $dwellingStats[$bucket][$status==='accepted'?'accepted':($status==='recheck'?'review':'open')]++;
        if ($blocked) $dwellingStats[$bucket]['blocking']++;
        $rows .= '<tr><td>'.$escape((string)$context['building_name']).'</td><td><a href="'.$escape($url.'&id='.(int)$record['id']).'">'.$escape((string)$record['title']).'</a></td><td>'.$escape($labels[$status] ?? $status).'</td><td>'.$escape((string)($payload['due_date'] ?? '')).'</td><td>'.($blocked?'Ja':'Nee').'</td></tr>';
      }
      $dwellingRows='';
      foreach ($dwellingStats as $did=>$stats) {
        if ($did===0 && !$stats['open'] && !$stats['review'] && !$stats['accepted']) continue;
        $dwellingRows .= '<tr><td>'.$escape($stats['label']).'</td><td>'.$stats['open'].'</td><td>'.$stats['review'].'</td><td>'.$stats['accepted'].'</td><td>'.$stats['blocking'].'</td></tr>';
      }
      if ($dwellingRows!=='') {
        $dwellingOverview .= '<details class="project-dossier-tools"><summary>'.$escape((string)$context['building_name']).' · woningen</summary><div class="project-table-scroll"><table><thead><tr><th>Woning</th><th>Open / herstel</th><th>Hercontrole</th><th>Akkoord</th><th>Blokkades</th></tr></thead><tbody>'.$dwellingRows.'</tbody></table></div></details>';
      }
    }
    if (!$hasHandoverContext) {
      $handoverHtml .= '<p role="status" class="project-muted">Geen toegankelijke kwaliteitsdossiers voor dit project.</p>';
    } else {
      $handoverHtml .= \Brebo\Office\Project\OfficeProjectWorkspace::handoverSummary($total,$open,$review,$accepted,$blocking)
        .'<p class="project-muted">Aantallen betreffen uitsluitend toegankelijke registraties, geen oplevervrijgave.</p>';
      if ($handoverBuildingLinks!=='') $handoverHtml.='<div class="project-handover-actions">'.$handoverBuildingLinks.'</div>';
      $handoverHtml .= '<h3>Restpunten</h3>';
      if ($rows==='') $handoverHtml.='<p class="project-workspace-empty">Nog geen toegankelijke restpunten geregistreerd.</p>';
      else $handoverHtml.='<div class="project-table-scroll"><table><thead><tr><th>Gebouw</th><th>Restpunt</th><th>Status</th><th>Termijn</th><th>Blokkade</th></tr></thead><tbody>'.$rows.'</tbody></table></div>';
      if ($dwellingOverview!=='') $handoverHtml.='<h3>Per woning</h3>'.$dwellingOverview;
    }
  } catch (\Throwable $handoverError) {
    error_log('Office handover overview unavailable: '.get_class($handoverError));
    $handoverHtml .= '<p>Opleveroverzicht tijdelijk niet beschikbaar.</p>';
  }
  $handoverHtml.=$handoverReportListHtml;
  if (getenv('OFFICE_TEST_RESTPOINT_REPORT_ENABLED')==='enabled') {
    try {
      require_once dirname(__DIR__).'/src/Governance/OfficeRestpointReport.php';
      $report=(new \Brebo\Office\Governance\OfficeRestpointReport($store))->build((string)$operator->operatorId,(int)$projectId);
      if (($_GET['handover_pdf']??null)==='1' && ($_SERVER['REQUEST_METHOD']??'')==='GET') {
        require_once dirname(__DIR__).'/src/Documents/OfficePdfWriter.php';
        $pdf=new \Brebo\Office\Documents\OfficePdfWriter();
        $pdf->heading('Concept-opleverrapport','Project '.(int)$projectId.' — geen definitieve vrijgave');
        $pdf->text(42,170,'Concept — bewijsstukken indien geactiveerd.',10);
        $y=195;
        foreach ($report['buildings'] as $b) {
          foreach ($b['restpoints'] as $p) {
            $lines=[$b['name'].' — Restpunt '.$p['id'],$p['title'],'Status: '.$p['status'].' | Revisie '.$p['revision']];
            foreach (['observation'=>'Constatering','remedy'=>'Herstel','evidence'=>'Bewijs'] as $key=>$label) $lines[]=$label.': '.(string)($p[$key]??'');
            foreach ($lines as $line) {
              foreach (explode("\n",wordwrap($line,80,"\n",true)) as $part) {
                if ($y>760) {$pdf->finishPage();$pdf->heading('Concept-opleverrapport','Project '.(int)$projectId);$y=170;}
                $pdf->text(42,$y,$part,10);$y+=15;
              }
            }
            $y+=15;
          }
        }
        if (getenv('OFFICE_TEST_RESTPOINT_PHOTOS_SCHEMA_VERIFIED')==='enabled') {
          foreach (['OfficePrivateFileStorage','OfficeDocumentRegistry','OfficeProjectDocumentService'] as $f) require_once dirname(__DIR__).'/src/Documents/'.$f.'.php';
          $documents=new \Brebo\Office\Documents\OfficeProjectDocumentService($db,new \Brebo\Office\Documents\OfficePrivateFileStorage((string)getenv('OFFICE_DOCUMENT_STORAGE_ROOT')),new \Brebo\Office\Documents\OfficeDocumentRegistry($db),new \Brebo\Office\Project\OfficeNativeProjectAccess($db));
          $markersReady=getenv('OFFICE_TEST_RESTPOINT_MARKERS_SCHEMA_VERIFIED')==='enabled';
          $renderer=null;
          if ($markersReady && getenv('OFFICE_TEST_RESTPOINT_PDF_ENABLED')==='enabled') {
            require_once dirname(__DIR__).'/src/Governance/Infrastructure/OfficeRestpointPdfRenderer.php';
            $renderer=new \Brebo\Office\Governance\Infrastructure\OfficeRestpointPdfRenderer();
          }
          $count=0;
          foreach ($report['buildings'] as $b) foreach ($b['restpoints'] as $p) {
            $q=$db->prepare("SELECT document_id,photo_role FROM office_restpoint_photos WHERE restpoint_id=? ORDER BY id");
            $q->execute([$p['id']]);$items=[];
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $photo) $items[]=['document_id'=>$photo['document_id'],'page'=>1,'label'=>$photo['photo_role'],'pdf'=>false];
            if ($renderer!==null) {
              $q=$db->prepare("SELECT DISTINCT m.document_id,m.page_number FROM office_restpoint_document_markers m JOIN office_documents d ON d.id=m.document_id AND d.original_id=m.original_id WHERE m.restpoint_id=? AND m.active=1 AND d.mime_type='application/pdf' AND d.lifecycle_status='active'");
              $q->execute([$p['id']]);
              foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $m) $items[]=['document_id'=>$m['document_id'],'page'=>(int)$m['page_number'],'label'=>'Tekening','pdf'=>true];
            }
            foreach ($items as $item) {
              if (++$count>40) throw new \RuntimeException('Te veel bewijsstukken voor deze export.');
              $file=$documents->authorizedDownload((int)$operator->operatorId,(int)$projectId,(int)$item['document_id']);
              if ($item['pdf']) {
                if ($file['mime_type']!=='application/pdf') throw new \RuntimeException('Ongeldig document.');
                $image=$renderer->render($file['path'],$item['page']);
              } else {
                if (!in_array($file['mime_type'],['image/jpeg','image/png'],true)) throw new \RuntimeException('Ongeldige foto.');
                $image=file_get_contents($file['path'],false,null,0,16000001);
                if ($image===false) throw new \RuntimeException('Foto niet leesbaar.');
              }
              $markers=[];
              if ($markersReady) {
                $q=$db->prepare("SELECT m.x_millionths,m.y_millionths,m.restpoint_id FROM office_restpoint_document_markers m JOIN office_documents d ON d.id=m.document_id AND d.original_id=m.original_id WHERE m.restpoint_id=? AND m.document_id=? AND m.page_number=? AND m.active=1");
                $q->execute([$p['id'],$item['document_id'],$item['page']]);
                foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $m) {$m['status']=$p['status'];$markers[]=$m;}
              }
              $pdf->finishPage();
              $pdf->heading('Concept-opleverrapport','Restpunt '.$p['id'].' — '.$item['label'].' — pagina '.$item['page']);
              $pdf->image($image,42,170,511,590,$markers);
            }
          }
        }
        $bytes=$pdf->render();
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="BREBO-concept-oplevering-'.(int)$projectId.'.pdf"');
        header('Content-Length: '.strlen($bytes));echo $bytes;exit;
      }
      $reportDocuments=null;
      if (getenv('OFFICE_TEST_RESTPOINT_PHOTOS_SCHEMA_VERIFIED')==='enabled') {
        foreach (['OfficePrivateFileStorage','OfficeDocumentRegistry','OfficeProjectDocumentService'] as $f) require_once dirname(__DIR__).'/src/Documents/'.$f.'.php';
        $reportDocuments=new \Brebo\Office\Documents\OfficeProjectDocumentService($db,new \Brebo\Office\Documents\OfficePrivateFileStorage((string)getenv('OFFICE_DOCUMENT_STORAGE_ROOT')),new \Brebo\Office\Documents\OfficeDocumentRegistry($db),new \Brebo\Office\Project\OfficeNativeProjectAccess($db));
      }
      $reportHtml='<p><a href="'.$escape($projectUrl.'&tab=oplevering&handover_pdf=1').'">Concept-PDF downloaden</a></p><details><summary>Concept-opleverrapport openen</summary><h3>Concept-opleverrapport</h3><p>Project '.(int)$projectId.' · '.$escape($report['generated_at']).' · Geen definitieve vrijgave</p>';
      foreach ($report['buildings'] as $b) {
        $reportHtml.='<h4>'.$escape((string)$b['name']).'</h4>';
        $dwellingNames=[];$roomNames=[];
        if (getenv('OFFICE_TEST_BUILDING_DWELLINGS_SCHEMA_VERIFIED')==='enabled') {
          $q=$db->prepare('SELECT id,dwelling_code,house_number FROM office_building_dwellings WHERE building_id=?');
          $q->execute([$b['id']]);
          foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $d) $dwellingNames[(int)$d['id']]=$d['dwelling_code'].' · '.$d['house_number'];
          if (getenv('OFFICE_TEST_BUILDING_DWELLING_ROOMS_SCHEMA_VERIFIED')==='enabled') {
            $q=$db->prepare('SELECT r.id,r.dwelling_id,r.room_code,r.room_name FROM office_building_dwelling_rooms r JOIN office_building_dwellings d ON d.id=r.dwelling_id WHERE d.building_id=?');
            $q->execute([$b['id']]);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $room) $roomNames[(int)$room['dwelling_id']][(int)$room['id']]=$room['room_code'].' · '.$room['room_name'];
          }
        }
        foreach ($b['restpoints'] as $p) {
          $link='/office-test/kwaliteit?'.http_build_query(['project_id'=>$projectId,'building_id'=>$b['id'],'id'=>$p['id']]);
          $reportHtml.='<article><h5>Restpunt '.(int)$p['id'].' — '.$escape((string)$p['title']).'</h5><p>Status: '.$escape($labels[$p['status']]??$p['status']).' · Revisie '.(int)$p['revision'].'</p><p>Woning: '.$escape($dwellingNames[$p['dwelling_id']]??($p['dwelling_id']?'Niet beschikbaar':'Niet toegewezen')).' · Ruimte: '.$escape($roomNames[$p['dwelling_id']][$p['room_id']]??($p['room_id']?'Niet beschikbaar':'Niet toegewezen')).'</p>';
          foreach (['owner'=>'Verantwoordelijke','due_date'=>'Termijn','observation'=>'Constatering','remedy'=>'Herstel','evidence'=>'Bewijs'] as $key=>$label) {
            $reportHtml.='<p>'.$escape($label).': '.$escape((string)($p[$key]??'')).'</p>';
          }
          if (getenv('OFFICE_TEST_RESTPOINT_PHOTOS_SCHEMA_VERIFIED')==='enabled') {
            $q=$db->prepare("SELECT rp.document_id,rp.photo_role FROM office_restpoint_photos rp JOIN office_documents d ON d.id=rp.document_id JOIN office_quality_checks qc ON qc.id=rp.restpoint_id WHERE qc.id=? AND qc.project_id=? AND qc.building_id=? AND d.lifecycle_status='active' AND d.mime_type IN ('image/jpeg','image/png') ORDER BY rp.id");
            $q->execute([$p['id'],$projectId,$b['id']]);
            $photos=$q->fetchAll(PDO::FETCH_ASSOC);
            foreach (['before'=>'Vóór herstel','after'=>'Na herstel','review'=>'Hercontrole'] as $role=>$label) {
              $group=array_filter($photos,static fn(array $photo):bool=>$photo['photo_role']===$role);
              if (!$group) continue;
              $reportHtml.='<h6>'.$escape($label).'</h6><div class="project-report-photos">';
              foreach ($group as $photo) {
                try { $reportDocuments->authorizedDownload((int)$operator->operatorId,(int)$projectId,(int)$photo['document_id']); }
                catch (\RuntimeException $denied) { continue; }
                $src=$link.'&photo='.(int)$photo['document_id'];
                $reportHtml.='<a href="'.$escape($src).'" class="project-report-image"><img loading="lazy" class="project-report-photo" src="'.$escape($src).'" alt="'.$escape($label).'">';
                if (getenv('OFFICE_TEST_RESTPOINT_MARKERS_SCHEMA_VERIFIED')==='enabled') {
                  $mq=$db->prepare("SELECT m.x_millionths,m.y_millionths FROM office_restpoint_document_markers m JOIN office_documents d ON d.id=m.document_id AND d.original_id=m.original_id WHERE m.restpoint_id=? AND m.document_id=? AND m.page_number=1 AND m.active=1 AND d.lifecycle_status='active'");
                  $mq->execute([$p['id'],$photo['document_id']]);
                  $color=match($p['status']){'accepted'=>'#18743d','recheck'=>'#a45a00',default=>'#b42318'};
                  foreach ($mq->fetchAll(PDO::FETCH_ASSOC) as $m) {
                    $reportHtml.=\Brebo\Office\Project\OfficeProjectWorkspace::reportMarker((int)$p['id'],(int)$m['x_millionths'],(int)$m['y_millionths'],(string)$p['status']);
                  }
                }
                $reportHtml.='</a>';
              }
              $reportHtml.='</div>';
            }
          }
          if (getenv('OFFICE_TEST_RESTPOINT_MARKERS_SCHEMA_VERIFIED')==='enabled' && getenv('OFFICE_TEST_RESTPOINT_PHOTOS_SCHEMA_VERIFIED')==='enabled' && getenv('OFFICE_TEST_RESTPOINT_PDF_ENABLED')==='enabled') {
            $q=$db->prepare("SELECT m.document_id,m.page_number,m.x_millionths,m.y_millionths,d.title FROM office_restpoint_document_markers m JOIN office_documents d ON d.id=m.document_id AND d.original_id=m.original_id JOIN office_quality_checks qc ON qc.id=m.restpoint_id WHERE qc.id=? AND qc.project_id=? AND qc.building_id=? AND m.active=1 AND d.lifecycle_status='active' AND d.mime_type='application/pdf' ORDER BY m.document_id,m.page_number,m.id");
            $q->execute([$p['id'],$projectId,$b['id']]);
            $pages=[];
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $m) $pages[$m['document_id'].':'.$m['page_number']][]=$m;
            foreach ($pages as $markers) {
              $first=$markers[0];
              try { $reportDocuments->authorizedDownload((int)$operator->operatorId,(int)$projectId,(int)$first['document_id']); }
              catch (\RuntimeException $denied) { continue; }
              $viewer=$link.'&drawing='.(int)$first['document_id'].'&page='.(int)$first['page_number'];
              $reportHtml.='<figure><figcaption>'.$escape((string)$first['title']).' — pagina '.(int)$first['page_number'].'</figcaption><a href="'.$escape($viewer).'" class="project-report-image"><img loading="lazy" class="project-report-drawing" src="'.$escape($viewer.'&render=1').'" alt="Tekeningpagina">';
              $color=match($p['status']){'accepted'=>'#18743d','recheck'=>'#a45a00',default=>'#b42318'};
              foreach ($markers as $m) {
                $reportHtml.=\Brebo\Office\Project\OfficeProjectWorkspace::reportMarker((int)$p['id'],(int)$m['x_millionths'],(int)$m['y_millionths'],(string)$p['status']);
              }
              $reportHtml.='</a></figure>';
            }
          }
          $reportHtml.='<p>Blokkade: '.($p['blocking']?'Ja':'Nee').' · <a href="'.$escape($link).'">Restpunt en bewijsstukken openen</a></p></article>';
        }
      }
      $handoverHtml.=$reportHtml.'</details>';
    } catch (\Throwable $reportError) {
      $handoverHtml.='<p>Concept-opleverrapport tijdelijk niet beschikbaar.</p>';
    }
  }
  $handoverHtml .= '</section>';
}
// Reuse governance ACL and records; do not infer quality from WBS or hours.
if ($activeTab === 'uitvoering' && \Brebo\Office\Intake\OfficeMount::isTest()
    && getenv('OFFICE_TEST_GOVERNANCE_ENABLED') === 'enabled'
    && getenv('OFFICE_TEST_GOVERNANCE_SCHEMA_VERIFIED') === 'enabled') {
  try {
    require_once dirname(__DIR__).'/src/Governance/bootstrap.php';
    $qualityStore = new \Brebo\Office\Governance\Infrastructure\PdoOfficeGovernanceStore($db);
    $qualityContexts = $qualityStore->contexts((string)$operator->operatorId, 'quality');
    $qualityHtml = '';
    foreach ($qualityContexts as $context) {
      if ((int)$context['project_id'] !== (int)$projectId) continue;
      $building = (int)$context['building_id'];
      $records = $qualityStore->listing((string)$operator->operatorId, 'quality', (int)$projectId, $building);
      $open = $late = $blocking = 0;
      $actions = '';
      foreach ($records as $record) {
        if ($record['status'] === 'accepted') continue;
        $open++;
        $payload = $record['payload'];
        $isLate = is_string($payload['due_date'] ?? null) && $payload['due_date'] < gmdate('Y-m-d');
        $isBlocking = !empty($payload['blocks_release']);
        if ($isLate) $late++;
        if ($isBlocking) $blocking++;
        if ($isLate || $isBlocking) {
          $actions .= '<li><a href="/office-test/kwaliteit?project_id='.(int)$projectId.'&amp;building_id='.$building.'&amp;id='.(int)$record['id'].'">'.$escape((string)$record['title']).'</a> — '.($isBlocking?'Vrijgaveblokkade':'Termijn verstreken').'</li>';
        }
      }
      $qualityHtml .= '<h4>'.$escape((string)$context['building_name']).'</h4><p>'.$open.' open · '.$late.' te laat · '.$blocking.' vrijgaveblokkades</p>'
        .($actions !== '' ? '<ul>'.$actions.'</ul>' : '')
        .'<p><a href="/office-test/kwaliteit?project_id='.(int)$projectId.'&amp;building_id='.$building.'">Kwaliteitsregister openen</a></p>';
    }
    if ($qualityHtml !== '') $executionHtml .= '<section class="project-panel"><h3>Kwaliteitsbewaking</h3>'.$qualityHtml.'</section>';
  } catch (\Throwable $qualityError) {
    error_log('Office execution quality overview unavailable: '.get_class($qualityError));
    $executionHtml .= '<p>Kwaliteitsbewaking tijdelijk niet beschikbaar.</p>';
  }
}
// Read-only project-scoped roster. Never fetch shifts from another project or bypass membership checks.
$projectWeekHtml = '<section class="project-panel"><h3>Weekplanning van dit project</h3>';
if ($activeTab !== 'arbeid-inzet') {
  // Other project tabs must not query personnel schedules or expose staffing details.
  $projectWeekHtml = '';
} elseif (!\Brebo\Office\Intake\OfficeMount::isTest()
    || getenv('OFFICE_TEST_INZET_SHIFTS_ENABLED') !== 'enabled'
    || getenv('OFFICE_TEST_INZET_SHIFTS_SCHEMA_VERIFIED') !== 'enabled') {
  $projectWeekHtml .= '<p class="project-muted">Weekplanning is niet geactiveerd.</p>';
} else {
  try {
    $monday=$labourMonday;
    $isoYear=(int)$monday->format('o');$isoWeek=(int)$monday->format('W');
    $projectWeekHtml .= '<p>Week ' . $isoWeek . ' · ' . $isoYear . '</p>';
    require_once dirname(__DIR__) . '/src/Inzet/OfficeInzetWeekShiftReadRepository.php';
    $weekShifts = (new \Brebo\Office\Inzet\OfficeInzetWeekShiftReadRepository($db))
      ->listWeek((string)$operator->operatorId, [(int)$projectId], $isoYear, $isoWeek);
    if ($weekShifts === []) {
      $projectWeekHtml .= '<p class="project-muted">Geen geplande diensten in deze week.</p>';
    } else {
      $projectWeekHtml .= '<div class="project-table-scroll"><table><thead><tr><th>Medewerker</th><th>Begin</th><th>Einde</th><th>Uren</th><th>Status</th></tr></thead><tbody>';
      $tz = new \DateTimeZone('Europe/Brussels');
      foreach ($weekShifts as $shift) {
        $begin = (new \DateTimeImmutable((string)$shift['starts_at'], new \DateTimeZone('UTC')))->setTimezone($tz);
        $end = (new \DateTimeImmutable((string)$shift['ends_at'], new \DateTimeZone('UTC')))->setTimezone($tz);
        $duration = max(0, $end->getTimestamp() - $begin->getTimestamp()) / 3600;
        $name = trim((string)($shift['person_name'] ?? ''));
        $projectWeekHtml .= '<tr><td>' . $escape($name !== '' ? $name : 'Niet toegewezen') . '</td><td>'
          . $escape($begin->format('d-m H:i')) . '</td><td>' . $escape($end->format('d-m H:i'))
          . '</td><td>' . number_format($duration, 2, ',', '.') . '</td><td>'
          . $escape((string)$shift['status']) . '</td></tr>';
      }
      $projectWeekHtml .= '</tbody></table></div>';
    }
  } catch (\Throwable $weekError) {
    $projectWeekHtml .= '<p class="project-muted">Weekplanning tijdelijk niet beschikbaar.</p>';
  }
}
$projectWeekHtml .= '</section>';
// One project-level entry point; existing Inzet and OnSite services remain the source of truth.
$projectLabourWeekHtml='';
$projectLabourFinanceHtml='';
if ($simpleWorkspace && in_array($activeTab,['overzicht','arbeid-inzet'],true)) {
  // The shared KPI include also loads the finance distribution reader used by the overview.
  require_once dirname(__DIR__).'/src/Dashboard/OfficeMainKpiView.php';
}
if ($simpleWorkspace && $activeTab==='arbeid-inzet') {
  $selectedLabourWeek=$labourMonday;
  try {
    $projectLabourWeekHtml=\Brebo\Office\Dashboard\OfficeMainKpiView::labour(
      \Brebo\Office\Dashboard\OfficeLabourWeeks::read($db,(string)$operator->operatorId,(int)$projectId,$selectedLabourWeek,1),
      (int)$projectId,false);
    if($activeTab==='arbeid-inzet'&&\Brebo\Office\Intake\OfficeNavigation::financeVisible()) {
      try{$projectLabourFinanceHtml=\Brebo\Office\Dashboard\OfficeMainKpiView::projectLabourFinance(
        \Brebo\Office\Dashboard\OfficePortfolioFinance::read($db,(string)$operator->operatorId,(int)$projectId));}catch(Throwable $financeError){}
    }
  } catch(Throwable $error) {
    $projectLabourWeekHtml='<section class="project-panel"><h2>Arbeid</h2><p>Weekbronnen tijdelijk niet beschikbaar.</p><a href="'.$escape($projectUrl.'&tab=arbeid-inzet').'">Open Arbeid</a></section>';
  }
}
$labourWeekUrl=$projectUrl.'&tab=arbeid-inzet';
$labourNav='<nav class="project-tool-links" aria-label="Arbeidsweek"><a href="'.$escape($labourWeekUrl.'&year='.$labourMonday->modify('-7 days')->format('o').'&week='.$labourMonday->modify('-7 days')->format('W')).'">← Vorige week</a><a href="'.$escape($labourWeekUrl).'">Huidige week</a><a href="'.$escape($labourWeekUrl.'&year='.$labourMonday->modify('+7 days')->format('o').'&week='.$labourMonday->modify('+7 days')->format('W')).'">Volgende week →</a></nav>';
$projectLiveClockHtml='';
if($simpleWorkspace&&$activeTab==='arbeid-inzet'&&$labourMonday->format('o-W')===$labourNow->format('o-W')&&getenv('OFFICE_ONSITE_SCHEMA_VERIFIED')==='enabled'){
  require_once dirname(__DIR__).'/src/Inzet/OfficeInzetLiveClock.php';
  $projectLiveClockHtml=\Brebo\Office\Inzet\OfficeInzetLiveClock::render($liveClockNonce,(int)$projectId);
}
$arbeidInzetHtml = '<div id="project-arbeid-inzet"><h2>Arbeid · week '.$labourMonday->format('W / o').'</h2>'.$labourNav.$projectLabourWeekHtml.$projectLabourFinanceHtml.$projectLiveClockHtml
  . '<p>Plan medewerkers, controleer OnSite-registraties en keur uren goed vanuit het bestaande Inzet-proces. De Werkbegroting bewaakt de kosten. OnSite verstuurt de geregistreerde uren automatisch; medewerkers hoeven geen urenstaat te verzenden.</p>'
  . '<div class="modules">'
  . '<div class="module"><strong>Personeelsplanning</strong><small>Projectteam, beschikbaarheid en geplande diensten. De weekkalender gebruikt de bestaande geautoriseerde Inzet-gegevens.</small><p><a href="' . $escape(\Brebo\Office\Intake\OfficeMount::basePath() . '/projecten?view=inzet&tab=planning&year='.$labourMonday->format('o').'&week='.$labourMonday->format('W')) . '">Centrale weekplanning openen</a></p><p><a href="' . $escape(\Brebo\Office\Intake\OfficeMount::basePath() . '/inzet/projectkaart?id=' . (int) $projectId) . '">Projectteam en zones</a></p></div>'
  . '<div class="module"><strong>OnSite · urencontrole</strong><small>Registraties beoordelen en, indien geactiveerd en bevoegd, goedkeuren en boeken.</small><p>'
  . ($inzetReviewUrl !== ''
      ? '<a class="project-hours-action" href="' . $escape($inzetReviewUrl.'&week='.$labourMonday->format('o-\WW')) . '">' . ($inzetCanApprove?'Uren beoordelen':'Aanwezigheid controleren') . '</a>'
      : 'Beoordelingsfunctie niet beschikbaar voor dit project of account.')
  . '</p></div>'
  . '</div>' . $projectWeekHtml . $inzetHtml . '</div>';
$financialSectionHtml = '<section id="project-financieel" aria-label="Contract en financiële afspraken">'
  . '<h3>Contract en financiële afspraken</h3>'
  . '<p>Contract, termijnen, meer- en minderwerk en projectfacturen.</p>';


// Financial dossier: explicit Finance ACL, independent of project read access.
$financeHtml = '';
$financeContracts = null;
try {
    foreach ([
        'OfficeProjectContractRepository.php',
        'OfficeProjectChangeOrderRepository.php',
        'OfficeProjectTermRepository.php',
        'OfficeProjectContractValue.php',
        'OfficeProjectFinanceOverview.php',
    ] as $file) {
        require_once dirname(__DIR__) . '/src/Project/' . $file;
    }
    require_once dirname(__DIR__) . '/src/Finance/OfficeFinanceAccess.php';

    $overview = new \Brebo\Office\Project\OfficeProjectFinanceOverview($db);
    $financeContracts = $overview->forProject(
        (string) $operator->operatorId,
        (int) $projectId
    );

    if ($financeContracts === []) {
        $financeHtml = '<p>Voor dit project zijn nog geen contracten geregistreerd.</p>';
    }

    $money = static function (string $amount): string {
        return '€ ' . number_format((float) $amount, 2, ',', '.');
    };

    // Reconcile accepted Deal amount with the existing Finance contract ledger.
    // Never auto-create or overwrite contracts: that requires a separately approved workflow.
    if (isset($contractPrice) && is_array($contractPrice)) {
        if (count($financeContracts) === 1) {
            $ledgerAmount = (string)$financeContracts[0]['contract']['contract_amount'];
            $acceptedCents = (string)$contractPrice['contract_amount_ex_vat_cents'];
            $ledgerCents = preg_match('/^(?:0|[1-9][0-9]{0,12})\\.[0-9]{2}$/D', $ledgerAmount)
                ? str_replace('.', '', $ledgerAmount) : null;
            if ($ledgerCents === null || (string)(int)$ledgerCents !== $acceptedCents) {
                $financeHtml .= '<p role="alert"><strong>Contractcontrole:</strong> oorspronkelijke contractsom in Finance wijkt af van de geaccepteerde Dealofferte. Controle vereist; geen automatische aanpassing.</p>';
            } else {
                $financeHtml .= '<p>Contractcontrole: oorspronkelijke contractsom komt overeen met de geaccepteerde Dealofferte.</p>';
                // Current value is calculated only from the verified Finance ledger;
                // never mix Deal forecast or quotation revisions into the cost budget.
                $verifiedValue = $financeContracts[0]['value'];
                $financeHtml .= '<p><strong>Actuele projectwaarde excl. btw: '
                    . $escape('€ '.number_format((float)$verifiedValue['current'],2,',','.'))
                    . '</strong> (contractprijs + goedgekeurd meerwerk - goedgekeurd minderwerk).</p>';
            }
        } elseif (count($financeContracts) > 1) {
            $financeHtml .= '<p role="alert">Meerdere projectcontracten: automatische vergelijking met de Dealofferte is niet eenduidig.</p>';
        } else {
            $financeHtml .= '<p role="alert">Geaccepteerde Dealofferte aanwezig, maar nog geen contract in Finance geregistreerd.</p>';
        }
    }

    foreach ($financeContracts as $entry) {
        $contract = $entry['contract'];
        $value = $entry['value'];

        $financeHtml .= '<section class="module">'
            . '<h3>Contract ' . $escape((string) ($contract['contract_number'] ?? $contract['id'])) . '</h3>'
            . '<dl>'
            . '<dt>Oorspronkelijke contractsom</dt><dd>' . $escape($money($value['original'])) . '</dd>'
            . '<dt>Goedgekeurd meerwerk</dt><dd>' . $escape($money($value['approved_more'])) . '</dd>'
            . '<dt>Goedgekeurd minderwerk</dt><dd>' . $escape($money($value['approved_less'])) . '</dd>'
            . '<dt>Actuele contractwaarde</dt><dd><strong>' . $escape($money($value['current'])) . '</strong></dd>'
            . '<dt>Geplande termijnen</dt><dd>' . $escape($money($entry['planned_terms_total'])) . '</dd>'
            . '</dl>';

        if ($entry['term_schedule_exceeded']) {
            $financeHtml .= '<p role="alert"><strong>Let op:</strong> '
                . 'de geplande termijnen overschrijden de actuele contractwaarde.</p>';
        }

        $financeHtml .= '<h4>Meer- en minderwerk</h4>';
        if ($entry['changes'] === []) {
            $financeHtml .= '<p>Geen wijzigingen geregistreerd.</p>';
        } else {
            $financeHtml .= '<table><thead><tr><th>Nummer</th><th>Omschrijving</th>'
                . '<th>Soort</th><th>Bedrag</th><th>Status</th></tr></thead><tbody>';
            foreach ($entry['changes'] as $change) {
                $financeHtml .= '<tr><td>' . $escape((string) $change['change_number'])
                    . '</td><td>' . $escape((string) $change['description'])
                    . '</td><td>' . $escape((string) $change['change_type'])
                    . '</td><td>' . $escape($money((string) $change['amount']))
                    . '</td><td>' . $escape((string) $change['status'])
                    . '</td></tr>';
            }
            $financeHtml .= '</tbody></table>';
        }

        $financeHtml .= '<h4>Termijnschema</h4>';
        if ($entry['terms'] === []) {
            $financeHtml .= '<p>Geen termijnen geregistreerd.</p>';
        } else {
            $financeHtml .= '<table><thead><tr><th>Termijn</th><th>Omschrijving</th>'
                . '<th>Bedrag</th><th>Status</th></tr></thead><tbody>';
            foreach ($entry['terms'] as $term) {
                $financeHtml .= '<tr><td>' . (int) $term['term_number']
                    . '</td><td>' . $escape((string) $term['description'])
                    . '</td><td>' . $escape($money((string) $term['amount']))
                    . '</td><td>' . $escape((string) $term['status'])
                    . '</td></tr>';
            }
            $financeHtml .= '</tbody></table>';
        }
        $financeHtml .= '</section>';
    }
} catch (\DomainException $e) {
    $financeHtml = '<p>Financiële gegevens zijn niet beschikbaar voor uw account.</p>';
} catch (\PDOException $e) {
    error_log('Office project finance overview unavailable: ' . $e->getCode());
    $financeHtml = '<p>Het financiële overzicht is nog niet beschikbaar.</p>';
}

if (is_array($financeContracts)) {
  require_once dirname(__DIR__).'/src/Project/OfficeProjectFinanceControls.php';
  $financeHtml.=\Brebo\Office\Project\OfficeProjectFinanceControls::render($db,(string)$operator->operatorId,$projectId,$csrfToken);
}
$workBudgetProcurement = null;
$procurementHtml = '';
// Read-only Office procurement commitments: independent of invoicing and bank transactions.
// Show only after Finance ACL succeeded, and only with explicit governance activation.
if (is_array($financeContracts)
    && getenv('OFFICE_TEST_GOVERNANCE_ENABLED') === 'enabled'
    && getenv('OFFICE_TEST_GOVERNANCE_SCHEMA_VERIFIED') === 'enabled') {
    try {
        require_once dirname(__DIR__) . '/src/Governance/bootstrap.php';
        require_once dirname(__DIR__) . '/src/Governance/OfficeProcurementOrderSource.php';
        $scopeQuery = $db->prepare('SELECT building_id FROM office_project_buildings WHERE project_id = ? ORDER BY building_id');
        $scopeQuery->execute([(int) $projectId]);
        $buildingIds = array_map('intval', $scopeQuery->fetchAll(PDO::FETCH_COLUMN));
        if ($buildingIds === []) {
            $procurementHtml .= '<section class="module"><h3>Inkoopverplichtingen</h3><p>Geen gebouwen gekoppeld; totaal niet beschikbaar.</p></section>';
        } else {
            $source = new \Brebo\Office\Governance\OfficeProcurementOrderSource(
                new \Brebo\Office\Governance\OfficeGovernanceService(
                    new \Brebo\Office\Governance\Infrastructure\PdoOfficeGovernanceStore($db)
                )
            );
            $commitment = $source->awardedProjectCommitment((string) $operator->operatorId, (int) $projectId, $buildingIds);
            // Reuse the exact ACL-scoped canonical order records in the single Werkbegroting.
            // A commitment is not a posted actual or an open balance.
            require_once dirname(__DIR__) . '/src/WorkingBudget/OfficeProcurementBudgetAdapter.php';
            $workBudgetProcurement = \Brebo\Office\WorkingBudget\OfficeProcurementBudgetAdapter::fromAwardedOrders(
                (int) $projectId, $commitment['orders']
            );
            if ($workBudgetProcurement['awarded_cents'] !== $commitment['commitment_cents']) {
                throw new \RuntimeException('Procurement totals do not reconcile.');
            }
            $procurementHtml .= '<section class="module"><h3>Verstrekte inkoopverplichtingen</h3><dl>'
                . '<dt>Totaal excl. btw</dt><dd><strong>€ '
                . number_format($commitment['commitment_cents'] / 100, 2, ',', '.')
                . '</strong></dd><dt>Aantal opdrachten</dt><dd>' . (int) $commitment['awarded_order_count']
                . '</dd></dl><p>Verplichtingen zijn geen geboekte kosten, facturen of betalingen.</p></section>';

            // Canonical locked work budget: read only, same authorized procurement scope.
            // A missing/uninstalled baseline must not suppress the existing commitments.
            if (getenv('OFFICE_TEST_WORK_BUDGET_KPIS_ENABLED') === 'enabled') {
                try {
                    require_once dirname(__DIR__) . '/src/Governance/OfficeWorkBudgetBaselineReader.php';
                    require_once dirname(__DIR__) . '/src/Governance/OfficeWorkBudgetCommitmentComparison.php';
                    require_once dirname(__DIR__) . '/src/Project/OfficeProjectBudgetKpiView.php';
                    $baseline = (new \Brebo\Office\Governance\OfficeWorkBudgetBaselineReader($db))->forProject((int) $projectId);
                    $comparison = \Brebo\Office\Governance\OfficeWorkBudgetCommitmentComparison::summarize($baseline, $commitment);
                    require_once dirname(__DIR__) . '/src/Finance/OfficeFinancialDisplaySettings.php';
                    $moneyDefaults = (new \Brebo\Office\Finance\OfficeFinancialDisplaySettings($db))->read();
                    $comparison['currency'] = $moneyDefaults['currency'];
                    $comparison['money_locale'] = $moneyDefaults['locale'];
                    $procurementHtml .= \Brebo\Office\Project\OfficeProjectBudgetKpiView::render($comparison);
                } catch (\Throwable $budgetError) {
                    error_log('Office locked work budget KPI unavailable: ' . get_class($budgetError));
                    $procurementHtml .= '<p>Vergelijking met de vastgestelde werkbegroting tijdelijk niet beschikbaar.</p>';
                }
            }

        }
    } catch (\DomainException | \InvalidArgumentException $e) {
        $procurementHtml .= '<p>Inkoopverplichtingen niet beschikbaar: onvoldoende inkooprechten of ongeldige projectscope.</p>';
    } catch (\PDOException $e) {
        error_log('Office procurement commitment read unavailable: ' . $e->getCode());
        $procurementHtml .= '<p>Inkoopverplichtingen tijdelijk niet beschikbaar.</p>';
    } catch (\Throwable $e) {
        error_log('Office procurement commitment unexpected failure: ' . get_class($e));
        $procurementHtml .= '<p>Inkoopverplichtingen tijdelijk niet beschikbaar.</p>';
    }
}
$workBudgetTabHtml = '<div id="project-werkbegroting"><h2>Werkbegroting</h2><p>Vastgestelde begroting, materialen, inkooporders en leveringen.</p>';
// Native work budget panel: Finance ACL must have succeeded, and rollout is test-only.
if (\Brebo\Office\Intake\OfficeMount::isTest()
    && getenv('OFFICE_TEST_WORK_BUDGET_PANEL_ENABLED') === 'enabled'
    && is_array($financeContracts)) {
    try {
        require_once dirname(__DIR__) . '/src/WorkingBudget/LockedBaselineLines.php';
        require_once dirname(__DIR__) . '/src/WorkingBudget/WorkingBudgetKpiProjection.php';
        require_once dirname(__DIR__) . '/src/WorkingBudget/ProjectBudgetReadModel.php';
        require_once dirname(__DIR__) . '/src/WorkingBudget/ProjectBudgetPanel.php';
        // Reuse the already ACL-scoped OnSite project overview; never book presence as costs.
        $laborEvidence = null;
        if (isset($inzetOverview) && is_array($inzetOverview)) {
            require_once dirname(__DIR__) . '/src/WorkingBudget/OnSiteLaborEvidence.php';
            $laborEvidence = \Brebo\Office\WorkingBudget\OnSiteLaborEvidence::summarize(
                $inzetOverview, (int)$projectId
            );
        }
        // Only posted ledger entries are eligible for the Werkbegroting actual labor row.
        // Missing schema or read errors remain unknown, never zero.
        $actualLabour = null;
        $budgetToday=(new \DateTimeImmutable('now',new \DateTimeZone('Europe/Amsterdam')))->format('Y-m-d');
        if (getenv('OFFICE_TEST_ACTUAL_LABOUR_COSTS_SCHEMA_VERIFIED') === 'enabled') {
            try {
                require_once dirname(__DIR__) . '/src/Inzet/OfficeActualLabourCostProjectReader.php';
                $actualLabour = (new \Brebo\Office\Inzet\OfficeActualLabourCostProjectReader($db))
                    ->forProject((int)$projectId,$budgetToday);
            } catch (\Throwable $actualLabourError) {
                error_log('Actual labour cost read unavailable: ' . get_class($actualLabourError));
            }
        }
        $workBudgetView = (new \Brebo\Office\WorkingBudget\ProjectBudgetReadModel($db))
            ->forAuthorizedProject((int)$projectId, $workBudgetProcurement, null, $laborEvidence);
        require_once dirname(__DIR__) . '/src/Finance/OfficeFinancialDisplaySettings.php';
        $moneyDefaults = (new \Brebo\Office\Finance\OfficeFinancialDisplaySettings($db))->read();
        $workBudgetView['currency'] = $moneyDefaults['currency'];
        $workBudgetView['money_locale'] = $moneyDefaults['locale'];
        $workBudgetView['actual_labor_costs'] = $actualLabour;
        $workBudgetView['source_status']['finance'] = 'not_reconciled';
        $workBudgetView['source_status']['labor_costs'] = $actualLabour !== null && $actualLabour['entries'] > 0
            ? 'posted_partial' : 'not_available';
        if ($activeTab==='werkbegroting') {
            try {
                require_once dirname(__DIR__).'/src/WorkingBudget/ProjectActualsComparison.php';
                $clockForBudget=null;
                if(getenv('OFFICE_ONSITE_SCHEMA_VERIFIED')==='enabled'){
                    try {
                        require_once dirname(__DIR__).'/src/Inzet/OfficeInzetActualTime.php';
                        $clockForBudget=\Brebo\Office\Inzet\OfficeInzetActualTime::forProject($db,(string)$operator->operatorId,(int)$projectId,$budgetToday);
                    } catch (\Throwable $hoursError) {
                        error_log('Office project actuals reviewed clock unavailable: '.$hoursError::class);
                    }
                }
                $workBudgetView['actuals_comparison']=\Brebo\Office\WorkingBudget\ProjectActualsComparison::build(
                    $workBudgetView,$clockForBudget,$actualLabour,$budgetToday);
                $workBudgetView['actuals_knowledge_create']=false;
                if(getenv('OFFICE_TEST_AI_KNOWLEDGE_ENABLED')==='enabled'
                    &&getenv('OFFICE_TEST_AI_KNOWLEDGE_SCHEMA_VERIFIED')==='enabled'){
                    try {
                        require_once dirname(__DIR__).'/src/Documents/OfficeAiKnowledgeAccess.php';
                        $workBudgetView['actuals_knowledge_create']=(new \Brebo\Office\Documents\OfficeAiKnowledgeAccess($db))
                            ((string)$operator->operatorId,'project',(string)$projectId,'create');
                    } catch (\Throwable $knowledgeError) {
                        error_log('Office actuals knowledge access unavailable: '.$knowledgeError::class);
                    }
                }
            } catch (\Throwable $actualsError) {
                error_log('Office project actuals comparison unavailable: '.$actualsError::class);
            }
        }
        $workBudgetTabHtml .= \Brebo\Office\WorkingBudget\ProjectBudgetPanel::render($workBudgetView);
        if ($actualLabour === null) {
            $workBudgetTabHtml .= '<p>Werkelijke arbeidskosten niet beschikbaar: kostenregister niet geverifieerd of niet leesbaar.</p>';
        } elseif ($actualLabour['entries'] === 0) {
            $workBudgetTabHtml .= '<p>Geen geboekte arbeidskosten beschikbaar. Dit is geen bevestiging dat het project geen arbeidskosten heeft.</p>';
        } else {
            $workBudgetTabHtml .= '<p>Arbeid · werkelijk: ' . (int)$actualLabour['entries']
                . ' unieke goedgekeurde urenboekingen. Onvolledige brondekking is mogelijk.</p>';
        }

        // Project-scoped, read-only material and procurement view.
        // The enclosing Finance ACL and test-only flag are mandatory.
        // A separate opt-in flag prevents queries before additive tables exist.
        if (getenv('OFFICE_TEST_MATERIAL_PROCUREMENT_PANEL_ENABLED') === 'enabled') {
            try {
                require_once dirname(__DIR__) . '/src/WorkingBudget/MaterialConsolidation.php';
                require_once dirname(__DIR__) . '/src/WorkingBudget/MaterialIdentityReadModel.php';
                require_once dirname(__DIR__) . '/src/WorkingBudget/MaterialProcurementProjection.php';
                require_once dirname(__DIR__) . '/src/WorkingBudget/ProjectMaterialProcurementReadModel.php';
                require_once dirname(__DIR__) . '/src/WorkingBudget/MaterialProcurementPanel.php';
                // Authorization is already enforced by the surrounding Finance scope.
                // Do not expose this reader from a route without equivalent ACL.
                $materialReader = new \Brebo\Office\WorkingBudget\ProjectMaterialProcurementReadModel(
                    $db,
                    static fn(int $requestedProject, int $actor, string $capability): bool =>
                        $requestedProject === (int)$projectId
                        && $actor === (int)$operator->operatorId
                        && $capability === 'view_project_procurement'
                );
                $materialView = $materialReader->forProject((int)$projectId, (int)$operator->operatorId);
                if ($materialView['state'] === 'ready') {
                    $workBudgetTabHtml .= \Brebo\Office\WorkingBudget\MaterialProcurementPanel::render($materialView['rows']);
                    if ($materialView['unmatched'] !== []) {
                        $workBudgetTabHtml .= '<p>Materiaalregels zonder gecontroleerde artikelidentiteit: '
                            . count($materialView['unmatched']) . '. Controle vereist.</p>';
                    }
                } else {
                    $workBudgetTabHtml .= '<p>Materiaalstaat nog niet beschikbaar: geen vergrendelde werkbegroting.</p>';
                }
            } catch (\Throwable $materialError) {
                error_log('Office material procurement panel unavailable: ' . get_class($materialError));
                $workBudgetTabHtml .= '<p>Materiaal &amp; Inkoop tijdelijk niet beschikbaar.</p>';
            }
        }
        if (getenv('OFFICE_BASE_PATH')==='/office-test'
            &&getenv('OFFICE_TEST_STOCK_ENABLED')==='enabled'
            &&getenv('OFFICE_TEST_STOCK_SCHEMA_VERIFIED')==='enabled') {
            try {
                require_once dirname(__DIR__).'/src/WorkingBudget/ProjectStockCustodyReadModel.php';
                $stockCustody=(new \Brebo\Office\WorkingBudget\ProjectStockCustodyReadModel($db))
                    ->forProject((int)$operator->operatorId,(int)$projectId);
                $workBudgetTabHtml.=\Brebo\Office\WorkingBudget\ProjectStockCustodyReadModel::render($stockCustody);
            } catch (\Throwable $stockCustodyError) {
                error_log('Office project stock custody unavailable: '.get_class($stockCustodyError));
                $workBudgetTabHtml.='<p>Voorraadpositie niet beschikbaar: controleer modulevrijgave en leesrechten.</p>';
            }
        }
    } catch (\Throwable $workBudgetError) {
        error_log('Office work budget panel unavailable: ' . get_class($workBudgetError));
        $workBudgetTabHtml .= '<p>Werkbegroting tijdelijk niet beschikbaar.</p>';
    }
} else {
    $workBudgetTabHtml .= is_array($financeContracts)
        ? '<p>Werkbegroting is nog niet geactiveerd in deze testomgeving.</p>'
        : '<p>Werkbegroting niet beschikbaar: Finance-leesrechten voor dit project vereist.</p>';
}
 $workBudgetTabHtml .= '</div>';
$financialSectionHtml .= $financeHtml . $procurementHtml . '</section>';

$planningHtml = '';
if ($activeTab === 'planning' && getenv('OFFICE_TEST_PROJECT_PLANNING_ENABLED') !== 'enabled') {
  $planningHtml='<section class="project-panel"><h2>Planning</h2><p>Projectplanning nog niet geactiveerd.</p></section>';
} elseif ($activeTab === 'planning') {
  $planningHtml = '<section class="project-panel project-baseline"><h2>Projectplanning</h2><p>Vaststellen van de planning geeft geen toestemming voor uitvoering.</p>';
  try {
    $planningSchema = $db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('office_project_plan_activities','office_project_plan_dependencies','office_project_plan_events')");
    if ((int)$planningSchema->fetchColumn() !== 3) {
      $planningHtml .= '<p>Planningsschema nog niet beschikbaar.</p>';
    } else {
      $planningRows = $db->prepare('SELECT a.id,a.code,a.title,a.status,a.starts_at,a.ends_at,a.planned_minutes,a.revision,w.code AS wbs_code,pe.after_json AS progress_evidence FROM office_project_plan_activities a INNER JOIN office_project_wbs_nodes w ON w.project_id=a.project_id AND w.id=a.wbs_node_id LEFT JOIN office_project_plan_events pe ON pe.project_id=a.project_id AND pe.activity_id=a.id AND pe.revision_after=a.revision AND pe.event_type=\'progress_recorded\' WHERE a.project_id=? ORDER BY a.code,a.id');
      $planningRows->execute([(int)$projectId]);
      $planningActivities = $planningRows->fetchAll(PDO::FETCH_ASSOC);
      // Read-only, project-scoped staffing check. Take-off and budget remain fail-closed.
      $planningPersonnelAssigned = false;
      try {
        $planningTeamQuery = $db->prepare(
          'SELECT COUNT(*) FROM office_inzet_project_team t ' .
          'JOIN office_inzet_people p ON p.id=t.person_id ' .
          'WHERE t.project_id=? AND p.active=1'
        );
        $planningTeamQuery->execute([(int)$projectId]);
        $planningPersonnelAssigned = (int)$planningTeamQuery->fetchColumn() > 0;
      } catch (\Throwable $planningTeamError) {
        // Missing or inaccessible staffing schema cannot authorize release.
      }
      // Verify the canonical accepted-project baseline, not a UI summary.
      $planningWorkBudgetLocked = false;
      try {
        $planningBudgetQuery = $db->prepare(
          'SELECT COUNT(*) FROM office_calc_work_budget_baselines b ' .
          'JOIN office_calc_crm_acceptance_transfers t ON t.id=b.acceptance_transfer_id ' .
          'WHERE t.office_project_id=? AND b.locked_at IS NOT NULL'
        );
        $planningBudgetQuery->execute([(int)$projectId]);
        $planningWorkBudgetLocked = (int)$planningBudgetQuery->fetchColumn() > 0;
      } catch (\Throwable $planningBudgetError) {
        // Missing baseline schema or inaccessible data cannot authorize release.
      }
      $planningTakeoffReleased = false;
      try {
        require_once dirname(__DIR__) . '/src/Project/OfficeProjectKickstartPolicy.php';
        require_once dirname(__DIR__) . '/src/Project/OfficeProjectPlanningTakeoffGate.php';
        $planningTakeoffReleased = (new \Brebo\Office\Project\OfficeProjectPlanningTakeoffGate($db))
          ->isReleased((int)$projectId);
      } catch (\Throwable $planningTakeoffError) {
        // Missing schema, incomplete checklist or inaccessible records block release.
      }
      require_once dirname(__DIR__) . '/src/Project/OfficeProjectPlanningReadiness.php';
      $planningReadiness = \Brebo\Office\Project\OfficeProjectPlanningReadiness::assess(
        $planningActivities,
        $planningTakeoffReleased, // Authoritative, fail-closed project Take-off release gate.
        $planningPersonnelAssigned,
        $planningWorkBudgetLocked // Canonical locked acceptance baseline.
      );
      $baselineReadiness = \Brebo\Office\Project\OfficeProjectPlanningReadiness::assessBaseline(
        $planningActivities,
        $planningTakeoffReleased,
        $planningWorkBudgetLocked
      );
      $states=array_unique(array_column($planningActivities,'status'));
      $baselineLabel=match(true){
        !$planningActivities=>'Geen activiteiten',
        count($states)===1 && in_array('draft',$states,true)=>'Concept',
        in_array('draft',$states,true)=>'Deels concept',
        !array_diff($states,['planned','ready','in_progress','completed','done'])=>'Vastgesteld',
        default=>'Controle nodig',
      };
      $planningHtml.='<p><strong>Planningstatus</strong> <output data-baseline-status>'.$baselineLabel.'</output></p>'
        .'<p><strong>Uitvoeringsvoorwaarden</strong> '.($planningReadiness['ready']?'Voldaan':'Geblokkeerd')
        .' · <a href="'.$escape($projectUrl.'&tab=werkvoorbereiding').'">Kickstart en vrijgave controleren</a></p>';
      $planningHtml .= '<h3>Uitvoeringsgereedheid (voorlopig)</h3>';
      $planningHtml .= '<p>Vrijgave wordt alleen beoordeeld op de projectgebonden Take-off, personeelsinzet, werkbegroting en volledige planningsgegevens.</p>';
      $planningHtml .= '<ul data-execution-blockers>';
      foreach ($planningReadiness['blockers'] as $planningBlocker) {
        $planningHtml .= '<li>' . htmlspecialchars($planningBlocker, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</li>';
      }
      $planningHtml .= '</ul>';
      $planningHtml .= '<h3>Basisplanning vaststellen</h3>';
      $planningHtml .= '<p>Personeelstoewijzing is hiervoor niet verplicht.</p>';
      $planningHtml .= '<ul data-baseline-blockers>';
      foreach ($baselineReadiness['blockers'] as $blocker) {
        $planningHtml .= '<li>' . htmlspecialchars(
          $blocker, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'
        ) . '</li>';
      }
      $planningHtml .= '</ul>';
      $allDraft=$planningActivities!==[] && count(array_filter($planningActivities,static fn(array $a):bool=>$a['status']==='draft'))===count($planningActivities);
      if(($_GET['baseline_saved']??'')==='1') $planningHtml.='<p role="status">Basisplanning vastgesteld.</p>';
      if($allDraft && (!$baselineReadiness['ready'] || !$canManage)){
        $planningHtml.='<button type="button" disabled>Basisplanning definitief vaststellen</button>'
          .(!$canManage?'<p>Beheerrecht vereist.</p>':'<p>Los eerst de bovenstaande blokkades op.</p>');
      }
      if($allDraft && $baselineReadiness['ready'] && $canManage){
        $revisionPairs=array_map(static fn(array $a):array=>[(int)$a['id'],(int)$a['revision']],$planningActivities);
        $planningHtml.='<form class="office-dossier-form" method="post" action="'.$escape($projectUrl.'&tab=planning').'">'
          .'<input type="hidden" name="csrf" value="'.$escape($csrfToken).'"><input type="hidden" name="planning_action" value="publish_baseline">'
          .'<input type="hidden" name="baseline_revisions" value="'.$escape(json_encode($revisionPairs,JSON_THROW_ON_ERROR)).'">'
          .'<p>Vaststellen vergrendelt de conceptactiviteiten. Dit is geen uitvoeringsvrijgave of personeelsboeking.</p><button type="submit">Basisplanning definitief vaststellen</button></form>';
      } elseif($planningActivities!==[] && !$allDraft){
        $planningHtml.='<p>Er zijn reeds vastgestelde activiteiten. Herziening van de basisplanning is nog niet beschikbaar.</p>';
      }
      require_once dirname(__DIR__) . '/src/Project/OfficeProjectPlanningGantt.php';
      // Only remove the legacy import prefix in the display copy.
      $originalActivities=$planningActivities;
      foreach($planningActivities as $position=>$activity){
        if(preg_match('/^PB25-\d+$/D',(string)$activity['code'])){
          $planningActivities[$position]['title']=preg_replace('/^Bronplanning v25\s*[-–—]\s*/iu','',(string)$activity['title']);
        }
      }
      $planningHtml .= \Brebo\Office\Project\OfficeProjectPlanningGantt::render($planningActivities);
      try {
        require_once dirname(__DIR__).'/src/Project/OfficeProjectPlanReader.php';
        $planningSummary=\Brebo\Office\Project\OfficeProjectPlanReader::enrich($db,[['id'=>(int)$projectId]]);
        $planningLabor=\Brebo\Office\Project\OfficeProjectPlanReader::laborLabel($planningSummary[0]);
        if($planningLabor!=='')$planningHtml.='<p class="project-muted">'.$escape($planningLabor).'</p>';
      } catch(\Throwable $planningLaborError) {
        $planningHtml.='<p class="project-muted">Arbeidsplanningbron tijdelijk niet beschikbaar.</p>';
      }
      $planningFormStart = '<form class="office-dossier-form" method="post" action="'.$escape($projectUrl.'&tab=planning').'">'
        .'<input type="hidden" name="csrf" value="'.$escape($csrfToken).'">';
      $planningFields = static function (array $activity = []) use ($escape): string {
        $localDate = static fn(?string $date): string => $date === null ? '' : str_replace(' ', 'T', substr($date, 0, 16));
        return '<label>Omschrijving <input name="title" maxlength="255" required value="'.$escape((string)($activity['title'] ?? '')).'"></label>'
          .'<label>Start <input type="datetime-local" name="starts_at" value="'.$escape($localDate($activity['starts_at'] ?? null)).'"></label>'
          .'<label>Einde <input type="datetime-local" name="ends_at" value="'.$escape($localDate($activity['ends_at'] ?? null)).'"></label>'
          .'<label>Minuten <input type="number" name="planned_minutes" min="0" max="4294967295" required value="'.(int)($activity['planned_minutes'] ?? 0).'"></label>'
          .'<button type="submit">Concept opslaan</button></form>';
      };
      if (($_GET['saved'] ?? '') === '1') $planningHtml .= '<p role="status">Conceptactiviteit opgeslagen.</p>';
      if ($simpleWorkspace && \Brebo\Office\Intake\OfficeMount::isTest()
          && is_array($financeContracts) && \Brebo\Office\Intake\OfficeNavigation::financeVisible()) {
        require_once dirname(__DIR__).'/src/Project/OfficeProjectDashboardSources.php';
        require_once dirname(__DIR__).'/src/Project/OfficeProjectDashboardView.php';
        $sources=new \Brebo\Office\Project\OfficeProjectDashboardSources($db,(string)$operator->operatorId);
        $asOf=(new \DateTimeImmutable('today',new \DateTimeZone('Europe/Amsterdam')))->format('Y-m-d');
        $costBookings=$laborValue=$combined=null;
        if(getenv('OFFICE_FINANCE_CENTER_ENABLED')==='enabled'
            && \Brebo\Office\Intake\OfficeNavigation::routeAvailable('/office-test/finance/administratie')){
          try{$costBookings=$sources->bookedCosts((int)$projectId,$asOf);}
          catch(\Throwable $error){error_log('Planning costs unavailable: '.$error::class);}
        }
        if(getenv('OFFICE_TEST_ACTUAL_LABOUR_COSTS_SCHEMA_VERIFIED')==='enabled'){
          try{$laborValue=$sources->valuedLabor((int)$projectId,$asOf);}
          catch(\Throwable $error){error_log('Planning labor unavailable: '.$error::class);}
        }
        try{
          $combined=$sources::visibleCostTotal($costBookings,$laborValue);
          $planBudget=($workBudgetView['currency']??'EUR')==='EUR'?($workBudgetView['kpis']['baseline_cents']??null):null;
          $laborBudget=null;
          if(is_int($planBudget)){
            foreach(($workBudgetView['cost_lines']??[]) as $line){
              if($line['cost_type']==='labor')$laborBudget=($laborBudget??0)+$line['baseline_cents'];
            }
          }
          $planningHtml.='<section class="project-panel"><h3>Budget en kosten in euro’s</h3>'
            .'<p>Begrote arbeid binnen de werkbegroting excl. btw: <strong>'
            .(is_int($laborBudget)?'€ '.number_format($laborBudget/100,2,',','.'):'—').'</strong></p>'
            .\Brebo\Office\Project\OfficeProjectDashboardView::costSummary($planBudget,$costBookings,$laborValue,$combined)
            .'<p>— betekent onbekend. Geplande uren tellen niet mee als gemaakte kosten.</p></section>';
        }catch(\Throwable $error){$planningHtml.='<p>Kostenoverzicht tijdelijk niet beschikbaar.</p>';}
      }
      if ($canManage && ($planningActivities===[] || $allDraft)) {
        $nodes = $db->prepare('SELECT id,code,title FROM office_project_wbs_nodes WHERE project_id=? ORDER BY sort_order,code,id');
        $nodes->execute([(int)$projectId]);
        $options = '';
        foreach ($nodes->fetchAll(PDO::FETCH_ASSOC) as $node) {
          $options .= '<option value="'.(int)$node['id'].'">'.$escape($node['code'].' — '.$node['title']).'</option>';
        }
        $planningHtml .= $options === ''
          ? '<p><a href="'.$escape($projectUrl.'&tab=wbs-rbs').'">Maak eerst een werkpakket aan</a></p>'
          : '<details class="project-dossier-tools"'.($planningActivities === [] ? ' open' : '').'><summary>Conceptactiviteit aanmaken</summary>'
              .$planningFormStart.'<input type="hidden" name="planning_action" value="create_draft">'
              .'<label>Werkpakket <select name="wbs_node_id" required><option value="">Kies een werkpakket</option>'.$options.'</select></label>'
              .'<label>Activiteitcode <input name="code" maxlength="64" required></label>'
              .$planningFields().'</details>';
      }
      if ($planningActivities !== []) {
        $planningHtml .= '<div class="project-table-scroll"><table><thead><tr><th>Activiteit</th><th>Omschrijving</th><th>WBS</th><th>Start</th><th>Einde</th><th>Minuten</th><th>Status</th><th>Revisie</th></tr></thead><tbody>';
        foreach ($planningActivities as $position=>$planningRow) {
          $planningHtml .= '<tr>';
          foreach (['code','title','wbs_code','starts_at','ends_at','planned_minutes','status','revision'] as $planningColumn) {
            $planningHtml .= '<td>'.$escape((string)($planningRow[$planningColumn] ?? '—')).'</td>';
          }
          $planningHtml .= '</tr>';
          if ($canManage && $planningRow['status'] === 'draft') {
            $planningHtml .= '<tr><td colspan="8"><details class="project-dossier-tools"><summary>Concept bewerken</summary>'
              .$planningFormStart.'<input type="hidden" name="planning_action" value="update_draft">'
              .'<input type="hidden" name="activity_id" value="'.(int)$planningRow['id'].'">'
              .'<input type="hidden" name="revision" value="'.(int)$planningRow['revision'].'">'
              .$planningFields($originalActivities[$position]).'</details></td></tr>';
          }
        }
        $planningHtml .= '</tbody></table></div>';
      }
      $dependencyRows = $db->prepare('SELECT p.code AS predecessor,s.code AS successor,d.dependency_type,d.lag_minutes FROM office_project_plan_dependencies d JOIN office_project_plan_activities p ON p.project_id=d.project_id AND p.id=d.predecessor_id JOIN office_project_plan_activities s ON s.project_id=d.project_id AND s.id=d.successor_id WHERE d.project_id=? ORDER BY p.code,s.code');
      $dependencyRows->execute([(int)$projectId]);
      $planningHtml .= '<h3>Afhankelijkheden</h3><ul>';
      foreach ($dependencyRows->fetchAll(PDO::FETCH_ASSOC) as $dependencyRow) {
        $planningHtml .= '<li>' . htmlspecialchars($dependencyRow['predecessor'] . ' → ' . $dependencyRow['successor'] . ' (' . $dependencyRow['dependency_type'] . ')', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</li>';
      }
      $planningHtml .= '</ul>';
      $historyRows = $db->prepare('SELECT a.code,e.revision_before,e.revision_after,e.actor_user_id,e.created_at FROM office_project_plan_events e JOIN office_project_plan_activities a ON a.project_id=e.project_id AND a.id=e.activity_id WHERE e.project_id=? ORDER BY e.id DESC LIMIT 20');
      $historyRows->execute([(int)$projectId]);
      $planningHtml .= '<h3>Laatste wijzigingen</h3><ul>';
      foreach ($historyRows->fetchAll(PDO::FETCH_ASSOC) as $historyRow) {
        $planningHtml .= '<li>' . htmlspecialchars($historyRow['code'] . ': ' . $historyRow['revision_before'] . ' → ' . $historyRow['revision_after'] . ' (' . $historyRow['created_at'] . ')', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</li>';
      }
      $planningHtml .= '</ul>';
    }
  } catch (\Throwable $planningError) {
    error_log('Office project planning read failed: ' . get_class($planningError));
    $planningHtml .= '<p>Planning tijdelijk niet beschikbaar.</p>';
  }
  $planningHtml .= '</section>';
}
$breakdownHtml = '';
if ($simpleWorkspace && $activeTab==='wbs-rbs') {
  $breakdownHtml='<section class="project-panel"><h2>Werkpakketten</h2><p>Maak een werkpakket, selecteer daarna medewerkers en geef instructies en documenten gericht vrij aan OnSite.</p>';
  if (getenv('OFFICE_TEST_WBS_RBS_ENABLED')!=='enabled') {
    $breakdownHtml.='<p>Werkpakketaanmaak nog niet geactiveerd.</p>'.$packageReleaseLink;
  } else {
    try {
      $packageRows=$db->prepare('SELECT id,project_id,parent_id,code,title,description,revision FROM office_project_wbs_nodes WHERE project_id=? ORDER BY sort_order,code,id LIMIT 201');
      $packageRows->execute([(int)$projectId]);
      $breakdownHtml.=\Brebo\Office\Project\OfficeProjectWorkspace::packages($packageRows->fetchAll(PDO::FETCH_ASSOC),$projectUrl,$csrfToken,$canManage,$packageReleaseLink!=='');
      if ($packageReleaseLink==='') $breakdownHtml.='<p>OnSite-vrijgave nog niet beschikbaar voor dit account of deze omgeving.</p>';
      else $breakdownHtml.='<p>'.$packageReleaseLink.'</p>';
    } catch (\Throwable $packageError) {
      error_log('Office project packages unavailable: '.$packageError::class);
      $breakdownHtml.='<p>Werkpakketten tijdelijk niet beschikbaar.</p>';
    }
  }
  $breakdownHtml.='</section>';
}
if (($activeTab === 'wbs-rbs' && !$simpleWorkspace) || ($activeTab === 'uitvoering' && !$simpleWorkspace && \Brebo\Office\Intake\OfficeMount::isTest() && getenv('OFFICE_TEST_WBS_RBS_ENABLED') === 'enabled') || ($simpleWorkspace && $activeTab==='wbs-rbs' && ($_GET['advanced']??'')==='1' && getenv('OFFICE_TEST_WBS_RBS_ENABLED')==='enabled')) {
  $previousBreakdownHtml=$breakdownHtml;
  $breakdownHtml = '<section><h2>WBS / RBS</h2>';
  if ($simpleWorkspace && $activeTab === 'wbs-rbs') {
    $breakdownHtml .= '<p>Maak het werkpakket hieronder aan. Selecteer daarna de medewerkers, instructies en documenten die via OnSite worden vrijgegeven.</p>';
    if ($packageReleaseLink !== '') $breakdownHtml .= '<nav class="project-tool-links" aria-label="OnSite-vrijgave">'.$packageReleaseLink.'</nav>';
    else $breakdownHtml .= '<p>OnSite-vrijgave nog niet beschikbaar voor dit account of deze omgeving.</p>';
  }
  if (!\Brebo\Office\Intake\OfficeMount::isTest()
      || getenv('OFFICE_TEST_WBS_RBS_ENABLED') !== 'enabled') {
    $breakdownHtml .= '<p>'.($simpleWorkspace?'Werkpakketten zijn nog niet geactiveerd.':'WBS/RBS is alleen beschikbaar in Office-test.').'</p>';
  } else {
    try {
      $breakdownTables = $db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('office_project_wbs_nodes','office_project_wbs_links','office_project_rbs_categories','office_project_rbs_risk_links')");
      if ((int)$breakdownTables->fetchColumn() !== 4) {
        $breakdownHtml .= '<p>WBS/RBS-datamodel nog niet geïnstalleerd.</p>';
      } else {
        require_once dirname(__DIR__) . '/src/Project/OfficeProjectBreakdown.php';
        require_once dirname(__DIR__) . '/src/Project/OfficeProjectBreakdownReader.php';
        require_once dirname(__DIR__) . '/src/Project/OfficeProjectBreakdownView.php';
        // Project read ACL was enforced before the project was loaded.
        $breakdownModel = (new \Brebo\Office\Project\OfficeProjectBreakdownReader($db))->read((int)$projectId);
        $breakdownHtml .= \Brebo\Office\Project\OfficeProjectBreakdownView::render(
          $breakdownModel, (int)$projectId, \Brebo\Office\Intake\OfficeMount::basePath()
        );
        if ($canManage && $activeTab === 'wbs-rbs') {
          $breakdownFormAction = $escape(\Brebo\Office\Intake\OfficeMount::basePath() . '/projecten/detail?id=' . (int)$projectId . '&tab=wbs-rbs');
          $breakdownCsrf = $escape($csrfToken);
          foreach (['wbs'=>'Werkpakket toevoegen','rbs'=>'Risicocategorie toevoegen'] as $kind=>$label) {
            $breakdownHtml .= '<form method="post" action="' . $breakdownFormAction . '"><h3>' . $escape($label) . '</h3>'
              . '<input type="hidden" name="csrf" value="' . $breakdownCsrf . '">'
              . '<input type="hidden" name="breakdown_action" value="create_' . $kind . '">'
              . '<label>Code <input name="code" maxlength="64" required></label> '
              . '<label>Omschrijving <input name="title" maxlength="200" required></label> '
              . '<label>Bovenliggend ID (optioneel) <input type="number" name="parent_id" min="1"></label> '
              . ($kind === 'wbs' ? '<label>Toelichting <textarea name="description"></textarea></label> ' : '')
              . '<button type="submit">Toevoegen</button></form>';
          }
          $breakdownHtml .= '<form method="post" action="' . $breakdownFormAction . '"><h3>Bestaand risico koppelen aan RBS</h3>'
            . '<input type="hidden" name="csrf" value="' . $breakdownCsrf . '">'
            . '<input type="hidden" name="breakdown_action" value="assign_risk">'
            . '<label>RBS-categorie ID <input type="number" name="category_id" min="1" required></label> '
            . '<label>Risico-ID <input type="number" name="risk_id" min="1" required></label> '
            . '<button type="submit">Risico koppelen</button></form>';
        }
      }
    } catch (\Throwable $breakdownError) {
      error_log('Office project breakdown read unavailable: ' . get_class($breakdownError));
      $breakdownHtml .= '<p>WBS/RBS tijdelijk niet beschikbaar.</p>';
    }
  }
  $breakdownHtml .= '</section>';
  if ($simpleWorkspace) $breakdownHtml=$previousBreakdownHtml.'<details class="project-dossier-tools" open><summary>Geavanceerde werk- en risicostructuur</summary>'.$breakdownHtml.'</details>';
}
if ($simpleWorkspace && $activeTab==='wbs-rbs' && getenv('OFFICE_TEST_WBS_RBS_ENABLED')==='enabled' && ($_GET['advanced']??'')!=='1') {
  $breakdownHtml.='<p><a href="'.$escape($projectUrl.'&tab=wbs-rbs&advanced=1').'">Geavanceerde werk- en risicostructuur</a></p>';
}


// The overview only uses verified project and building data. CRM, planning and finance
// are explicitly marked as pending until an authorized canonical reader is connected.
$metric = static function (string $label, string $value, string $description = '') use ($escape): string {
  return '<article class="project-metric"><span>' . $escape($label) . '</span><strong>' . $escape($value) . '</strong>'
    . ($description !== '' ? '<small>' . $escape($description) . '</small>' : '') . '</article>';
};
$totalContractCents = null;
$financeMetric = $metric('Actuele opdrachtsom', '—', 'Financiële toegang of contractgegevens ontbreken');
if (is_array($financeContracts) && $financeContracts !== []) {
  $totalContractCents = 0;
  foreach ($financeContracts as $financeEntry) {
    $currentValue = (string) ($financeEntry['value']['current'] ?? '');
    if (!preg_match('/^(0|[1-9][0-9]{0,12})(?:\.[0-9]{1,2})?$/D', $currentValue)) {
      $totalContractCents = -1;
      break;
    }
    [$euros, $cents] = array_pad(explode('.', $currentValue, 2), 2, '0');
    $totalContractCents += ((int) $euros * 100) + (int) str_pad($cents, 2, '0');
  }
  if ($totalContractCents >= 0) {
    $financeMetric = $metric('Actuele opdrachtsom', '€ ' . number_format($totalContractCents / 100, 2, ',', '.'), 'Geautoriseerde contracten inclusief goedgekeurde wijzigingen');
  }
}
require_once dirname(__DIR__) . '/src/Project/OfficeProjectPageStructure.php';
$statusLabel = \Brebo\Office\Project\OfficeProjectPageStructure::statusLabel($project['status'] ?? null);
$overviewPlanLabel = 'Niet vastgelegd';
$overviewPlanHtml = '<p class="project-muted">Geen projectplanning vastgelegd.</p>';
if ($activeTab === 'overzicht') {
  try {
    require_once dirname(__DIR__) . '/src/Project/OfficeProjectPlanReader.php';
    $plannedProject = \Brebo\Office\Project\OfficeProjectPlanReader::enrich($db, [$project])[0];
    if (!empty($plannedProject['plan_items'])) {
      $overviewPlanLabel = $plannedProject['planned_start'].' t/m '.$plannedProject['planned_end'];
      $overviewPlanHtml = '<ul>';
      foreach ($plannedProject['plan_items'] as $planItem) {
        $overviewPlanHtml .= '<li>'.$escape((string)$planItem['title']).' · '.$escape((string)$planItem['planned_start']).' t/m '.$escape((string)$planItem['planned_end']).' · '.$escape((string)$planItem['status']).'</li>';
      }
      $overviewPlanHtml .= '</ul>';
    }
  } catch (\Throwable $planError) {
    $overviewPlanLabel = 'Niet beschikbaar';
    $overviewPlanHtml = '<p class="project-muted">Projectplanning tijdelijk niet beschikbaar.</p>';
    error_log('Office project overview planning unavailable: '.get_class($planError));
  }
}
$overviewCrmHtml = '<p class="project-muted">CRM-toegang vereist.</p>';
$overviewScopeHtml = $overviewCrmHtml;
if (($activeTab === 'overzicht' || ($simpleWorkspace && $activeTab === 'dossier')) && $operator->canEditCrm && \Brebo\Office\Intake\OfficeMount::isTest()) {
  try {
    require_once dirname(__DIR__).'/src/Crm/OfficeCrmProjectHandoff.php';
    $q = $db->prepare("SELECT opportunity_id AS deal_id, relation_id FROM office_crm_direct_project_transfers WHERE project_id=? UNION ALL SELECT crm_opportunity_id AS deal_id, NULL AS relation_id FROM office_calc_crm_acceptance_transfers WHERE office_project_id=?");
    $q->execute([$projectId,$projectId]);
    $links = $q->fetchAll(PDO::FETCH_ASSOC);
    $overviewCrmHtml = '<p class="project-muted">Geen unieke geverifieerde Deal-koppeling.</p>';
    $overviewScopeHtml = $overviewCrmHtml;
    if (count($links) === 1 && ctype_digit((string)$links[0]['deal_id']) && (new \Brebo\Office\Crm\OfficeCrmProjectHandoff($db))->projectId((int)$links[0]['deal_id']) === (int)$projectId) {
      $q = $db->prepare('SELECT o.relation_id,o.description,r.display_name FROM office_crm_opportunities o JOIN office_crm_relations r ON r.id=o.relation_id WHERE o.id=?');
      $q->execute([(int)$links[0]['deal_id']]);
      $deal = $q->fetch(PDO::FETCH_ASSOC);
      if ($deal && ($links[0]['relation_id'] === null || (int)$links[0]['relation_id'] === (int)$deal['relation_id'])) {
        $overviewCrmHtml = '<p><strong>'.$escape((string)$deal['display_name']).'</strong></p>';
        $q = $db->prepare("SELECT p.given_name,p.family_name FROM office_crm_contact_people p JOIN office_crm_relation_contacts c ON c.contact_id=p.id WHERE c.relation_id=? AND p.status='active' ORDER BY c.is_primary DESC,p.family_name,p.given_name,p.id");
        $q->execute([(int)$deal['relation_id']]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $contact) {
          $overviewCrmHtml .= '<p>'.$escape(trim($contact['given_name'].' '.$contact['family_name'])).'</p>';
        }
        $overviewScopeHtml = '<p class="project-muted">Oorspronkelijke CRM-scope (geen contractscope)</p><p>'.$escape(trim((string)$deal['description']) ?: 'Niet vastgelegd').'</p>';
      }
    }
  } catch (\Throwable $crmError) {
    $overviewCrmHtml = $overviewScopeHtml = '<p class="project-muted">CRM-gegevens tijdelijk niet beschikbaar.</p>';
    error_log('Office project overview CRM unavailable: '.get_class($crmError));
  }
}
$overviewTeamHtml = '<p class="project-muted">Projectteam niet beschikbaar.</p>';
$overviewStartHtml = '<p class="project-muted">Startdossier niet beschikbaar.</p>';
if ($activeTab === 'overzicht' && \Brebo\Office\Intake\OfficeMount::isTest()) {
  try {
    $q = $db->prepare('SELECT p.display_name,t.role_label FROM office_inzet_project_team t JOIN office_inzet_people p ON p.id=t.person_id WHERE t.project_id=? AND p.active=1 ORDER BY p.display_name,p.id');
    $q->execute([$projectId]);
    $team = $q->fetchAll(PDO::FETCH_ASSOC);
    $overviewTeamHtml = '<p>'.count($team).' actieve teamleden</p>';
    foreach ($team as $member) {
      $overviewTeamHtml .= '<p>'.$escape((string)$member['display_name']).' · '.$escape(trim((string)$member['role_label']) ?: 'Rol niet vastgelegd').'</p>';
    }
  } catch (\Throwable $teamError) {
    error_log('Office project overview team unavailable: '.get_class($teamError));
  }
  if (getenv('OFFICE_TEST_PROJECT_KICKSTART_ENABLED') === 'enabled') {
    try {
      require_once dirname(__DIR__).'/src/Project/OfficeProjectKickstartReadModel.php';
      $start = (new \Brebo\Office\Project\OfficeProjectKickstartReadModel($db))->forAuthorizedScope((int)$projectId,'project',0);
      $overviewStartHtml = $start === null ? '<p>Nog geen startdossier aangemaakt.</p>' :
        '<p>Status: '.$escape((string)$start['status']).'</p><p>Kritieke open punten: '.(int)$start['critical_open_points'].'</p>';
    } catch (\Throwable $startError) {
      error_log('Office project overview start unavailable: '.get_class($startError));
    }
  }
}
$overviewMetrics = '<div class="project-metrics">'
  . $financeMetric
  . $metric('Gebouwen', (string) count($buildings), 'Gekoppeld aan dit project')
  . $metric('Woningen projectdoel', $dwellingTarget === null ? '—' : (string) $dwellingTarget, 'Vastgelegd projectdoel')
  . $metric('Woningen ingedeeld', $allocatedDwellings === null ? '—' : (string) $allocatedDwellings, 'Toegewezen aan woningtypen')
  . '</div>';
$workBudgetControlHtml = '';
if (isset($workBudgetView) && is_array($workBudgetView) && is_array($financeContracts)) {
  $budgetMoney = static fn(?int $cents): string => $cents === null ? 'Niet beschikbaar' : '€ '.number_format($cents/100,2,',','.');
  $postedLabor = $workBudgetView['actual_labor_costs'] ?? null;
  $workBudgetControlHtml = '<section aria-label="Projectbewaking"><h2>Projectbewaking</h2><div class="project-metrics">'
    . $metric('Vastgestelde werkbegroting', $budgetMoney($workBudgetView['kpis']['baseline_cents']), 'Vergrendelde calculatiebasis')
    . $metric('Verstrekte inkoopopdrachten', $budgetMoney($workBudgetView['kpis']['awarded_cents']), 'Verplichtingen; geen betalingen')
    . $metric('Geboekte arbeidskosten', $budgetMoney(is_array($postedLabor) && $postedLabor['entries'] > 0 ? $postedLabor['actual_cost_cents'] : null), 'Alleen gewaardeerde goedgekeurde uren; dekking kan onvolledig zijn')
    . $metric('Totale werkelijke kosten', $budgetMoney($workBudgetView['kpis']['actual_cents']), 'FinanceCenter nog niet gereconcilieerd')
    . '</div><a href="'.$escape($projectUrl.'&tab=werkbegroting').'">Werkbegroting en broncontrole openen</a></section>';
}
$overviewFinanceHtml = '<p class="project-muted">Financiële gegevens niet beschikbaar.</p>';
if (is_array($financeContracts)) {
  $formatOverviewMoney = static fn(?int $cents): string => $cents === null ? 'Niet beschikbaar' : '€ '.number_format($cents/100,2,',','.');
  $salesCents = is_int($totalContractCents) && $totalContractCents >= 0 ? $totalContractCents : null;
  $baselineCents = $workBudgetView['kpis']['baseline_cents'] ?? null;
  $baselineCents = is_int($baselineCents) && $baselineCents >= 0 ? $baselineCents : null;
  $budgetResult = $salesCents !== null && $baselineCents !== null ? $salesCents - $baselineCents : null;
  $budgetMargin = $budgetResult !== null && $salesCents > 0 ? number_format(100 * $budgetResult / $salesCents, 1, ',', '.').'%' : 'Niet beschikbaar';
  $forecastCents = $workBudgetView['kpis']['forecast_cents'] ?? null;
  $forecastResult = $salesCents !== null && is_int($forecastCents) ? $salesCents - $forecastCents : null;
  $overviewFinanceHtml = '<dl><dt>Actuele opdrachtsom</dt><dd>'.$escape($formatOverviewMoney($salesCents)).'</dd>'
    .'<dt>Vastgestelde kostprijs</dt><dd>'.$escape($formatOverviewMoney($baselineCents)).'</dd>'
    .'<dt>Begroot resultaat</dt><dd>'.$escape($formatOverviewMoney($budgetResult)).'</dd>'
    .'<dt>Begrote marge</dt><dd>'.$escape($budgetMargin).'</dd>'
    .'<dt>Verwachte eindkosten</dt><dd>'.$escape($formatOverviewMoney(is_int($forecastCents) ? $forecastCents : null)).'</dd>'
    .'<dt>Verwacht eindresultaat</dt><dd>'.$escape($formatOverviewMoney($forecastResult)).'</dd></dl>'
    .'<p class="project-muted">Begroot resultaat op oorspronkelijke kostprijsbasis; geen actuele eindprognose. Scopewijzigingen kunnen aanvullende kosten vereisen.</p>';
}
$progressGraph = '';
if ($dwellingTarget !== null && $dwellingTarget > 0 && $allocatedDwellings !== null) {
  $pct = min(100, max(0, 100 * $allocatedDwellings / $dwellingTarget));
  $progressGraph = '<progress class="project-progress" value="' . round($pct, 1) . '" max="100" aria-label="Woningen aan woningtypen toegewezen">' . round($pct, 1) . '%</progress>'
    . '<p class="project-muted">' . number_format($pct, 1, ',', '.') . '% van de woningen is aan woningtypen toegewezen. Dit is geen uitvoeringsvoortgang.</p>';
}
$attention = [];
if ($dwellingTarget !== null && $allocatedDwellings !== null && $dwellingTarget !== $allocatedDwellings) {
  $attention[] = 'Woningverdeling: ' . $allocatedDwellings . ' van ' . $dwellingTarget . ' toegewezen.';
}
if (count($buildings) === 0) $attention[] = 'Er zijn nog geen gebouwen gekoppeld.';
$attentionHtml = $attention === [] ? '<p class="project-muted">Geen afwijkingen in de beschikbare gebouwgegevens.</p>' : '<ul>';
foreach ($attention as $item) $attentionHtml .= '<li>' . $escape($item) . '</li>';
if ($attention !== []) $attentionHtml .= '</ul>';
$dashboardHtml = '<div class="project-dashboard"><h2>Project in één oogopslag</h2>' . $overviewMetrics . $workBudgetControlHtml
  . '<div class="project-dashboard-grid"><article class="project-panel"><h3>Woningverdeling</h3>' . $progressGraph
  . '<p class="project-muted">Bron: gekoppelde gebouwen en woningtypen.</p></article>'
  . '<article class="project-panel"><h3>Aandachtspunten</h3>' . $attentionHtml . '</article>'
  . '<article class="project-panel"><h3>Opdrachtgever & contactpersonen</h3>' . $overviewCrmHtml . '</article>'
  . '<article class="project-panel"><h3>Contract & resultaat</h3>' . $overviewFinanceHtml . '<p><a href="' . $escape($projectUrl.'&tab=werkbegroting') . '">Werkbegroting openen</a></p></article>'
  . '<article class="project-panel"><h3>Planning & uitvoering</h3>' . $overviewPlanHtml . '<p><a href="' . $escape($projectUrl.'&tab=uitvoering') . '">Uitvoering openen</a></p></article>'
  . '<article class="project-panel"><h3>Projectteam</h3>' . $overviewTeamHtml . '<p><a href="' . $escape($projectUrl.'&tab=arbeid-inzet') . '">Arbeid &amp; Inzet openen</a></p></article>'
  . '<article class="project-panel"><h3>Werkvoorbereiding &amp; vrijgave</h3>' . $overviewStartHtml . '<p><a href="' . $escape($projectUrl.'&tab=werkvoorbereiding') . '">Kickstart openen</a></p></article>'
  . '<article class="project-panel"><h3>Projectomschrijving</h3>' . $overviewScopeHtml . '</article></div></div>';

// Compact native dashboard uses only authorized, reconciled source data.
if ($simpleWorkspace && $activeTab==='overzicht') {
  require_once dirname(__DIR__).'/src/Project/OfficeProjectDashboardView.php';
  $dashboardView=\Brebo\Office\Project\OfficeProjectDashboardView::class;
  require_once dirname(__DIR__).'/src/Project/OfficeProjectDashboardSources.php';
  $dashboardSources=new \Brebo\Office\Project\OfficeProjectDashboardSources($db,(string)$operator->operatorId);
  $dashboardToday=(new \DateTimeImmutable('now',new \DateTimeZone('Europe/Brussels')))->format('Y-m-d');
  $position=null;
  $bookedCosts=null;
  $valuedLabor=null;
  $visibleCostTotal=null;
  $approvedHistory=null;
  $planningStatus=null;
  try {
    $approvedHistory=$dashboardSources->approvedHours((int)$projectId,$dashboardToday);
  } catch (\Throwable $error) {
    error_log('Office project approved hours unavailable: '.$error::class);
  }
  if (getenv('OFFICE_TEST_PROJECT_PLANNING_ENABLED')==='enabled') {
    try {
      $planningStatus=$dashboardSources->planning((int)$projectId,$dashboardToday);
    } catch (\Throwable $error) {
      error_log('Office project planning status unavailable: '.$error::class);
    }
  }
  $salesNet=null;
  $financeVisible=is_array($financeContracts) && \Brebo\Office\Intake\OfficeNavigation::financeVisible();
  if ($financeVisible && getenv('OFFICE_FINANCE_CENTER_ENABLED')==='enabled'
      && \Brebo\Office\Intake\OfficeNavigation::routeAvailable('/office-test/finance/administratie')) {
    try {
      require_once dirname(__DIR__).'/src/Finance/Center/ProjectPurchasePosition.php';
      $position=(new \Brebo\Office\Finance\Center\ProjectPurchasePosition($db,(string)$operator->operatorId))
        ->read((int)$projectId,$dashboardToday);
    } catch (\Throwable $error) {
      error_log('Office project purchase position unavailable: '.$error::class);
    }
  }
  if ($financeVisible && getenv('OFFICE_FINANCE_CENTER_ENABLED')==='enabled'
      && \Brebo\Office\Intake\OfficeNavigation::routeAvailable('/office-test/finance/administratie')) {
    try {
      $bookedCosts=$dashboardSources->bookedCosts((int)$projectId,$dashboardToday);
    } catch (\Throwable $error) {
      error_log('Office project booked costs unavailable: '.$error::class);
    }
  }
  if ($financeVisible && getenv('OFFICE_TEST_ACTUAL_LABOUR_COSTS_SCHEMA_VERIFIED')==='enabled') {
    try {
      $valuedLabor=$dashboardSources->valuedLabor((int)$projectId,$dashboardToday);
    } catch (\Throwable $error) {
      error_log('Office project valued labor unavailable: '.$error::class);
    }
  }
  try {
    $visibleCostTotal=$dashboardSources::visibleCostTotal($bookedCosts,$valuedLabor);
  } catch (\Throwable $error) {
    error_log('Office project cost total unavailable: '.$error::class);
  }
  if ($financeVisible && getenv('OFFICE_SALES_ENABLED')==='enabled' && getenv('OFFICE_SALES_SCHEMA_VERIFIED')==='enabled'
      && \Brebo\Office\Intake\OfficeNavigation::routeAvailable('/office-test/finance/verkoop')) {
    try {
      require_once dirname(__DIR__).'/src/Sales/OfficeSalesService.php';
      $invoices=(new \Brebo\Office\Sales\OfficeSalesService($db,(string)$operator->operatorId))->list((int)$projectId);
      // The list is bounded: never silently use a partial total.
      if (count($invoices)<200) {
        $salesNet=0;
        foreach($invoices as $invoice) {
          if (in_array($invoice['status'],['dispatching','reconciliation_required'],true)) {
            $salesNet=null;break;
          }
          if (!in_array($invoice['status'],['sent','paid'],true)) continue;
          $amount=filter_var($invoice['net_cents'],FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
          if (!is_int($amount)||$amount>PHP_INT_MAX-$salesNet) {$salesNet=null;break;}
          $salesNet+=$amount;
        }
      }
    } catch (\Throwable $error) {
      $salesNet=null;
      error_log('Office project sales KPI unavailable: '.$error::class);
    }
  }
  $budget=$financeVisible?($workBudgetView['kpis']['baseline_cents']??null):null;
  $actual=$financeVisible?($workBudgetView['kpis']['actual_cents']??null):null;
  $budgetHours=$financeVisible?$dashboardSources::budgetHours($workBudgetView['execution_snapshot']??null):null;
  $approved=$approvedHistory['seconds']??null;
  $forecast=$financeVisible?($workBudgetView['kpis']['forecast_cents']??null):null;
  $contract=$financeVisible && is_int($totalContractCents) && $totalContractCents>=0?$totalContractCents:null;
  $result=$contract!==null&&is_int($forecast)?$contract-$forecast:null;
  $moneyValue=static fn(?int $cents):string=>$cents===null?'—':'€ '.number_format($cents/100,2,',','.');
  $metrics='<div class="project-metrics project-dashboard-kpis">'
    .$metric('Opdrachtsom',$moneyValue($contract),'Excl. btw')
    .$metric('Werkbegroting',$moneyValue($budget),'Vastgestelde kostprijs excl. btw')
    .$metric('Verwacht resultaat',$moneyValue($result),'Prognose eindresultaat')
    .$metric($actual!==null?'Werkelijke kosten':'Geboekte kosten',$moneyValue($actual??$visibleCostTotal),$actual!==null?'Gereconcilieerde kosten excl. btw':'Zichtbare bronboekingen excl. btw; geen volledige kostenreconciliatie')
    .$metric('Gefactureerd',$moneyValue($salesNet),'Verzonden verkoopfacturen excl. btw')
    .$metric('Activiteiten afgerond',$planningStatus===null?'—':$planningStatus['counts']['done'].' / '.$planningStatus['active'],'WBS-planningsstatus; geen fysiek percentage').'</div>';
  $registered=$workBudgetView['labor_evidence']['duration_seconds']??null;
  if ($registered===null && isset($inzetOverview) && is_array($inzetOverview)) {
    try {
      require_once dirname(__DIR__).'/src/WorkingBudget/OnSiteLaborEvidence.php';
      $registered=\Brebo\Office\WorkingBudget\OnSiteLaborEvidence::summarize($inzetOverview,(int)$projectId)['duration_seconds'];
    } catch (\Throwable $ignored) {}
  }
  $actualTime=null;
  if(getenv('OFFICE_ONSITE_SCHEMA_VERIFIED')==='enabled') {
    try {
      require_once dirname(__DIR__).'/src/Inzet/OfficeInzetActualTime.php';
      $actualTime=\Brebo\Office\Inzet\OfficeInzetActualTime::forProject($db,(string)$operator->operatorId,(int)$projectId,$dashboardToday);
    } catch(\Throwable $error) {error_log('Office project actual clock hours unavailable: '.$error::class);}
  }
  $chartContent=$dashboardView::chartGrid(
    $dashboardView::costSummary($budget,$bookedCosts,$valuedLabor,$visibleCostTotal),
    $dashboardView::hours($registered,$approved,$projectUrl,$budgetHours,$approvedHistory,$valuedLabor['seconds']??null,$actualTime),
    $dashboardView::finance($position,$budget,$projectUrl,$bookedCosts,$valuedLabor,$visibleCostTotal,false),
    $dashboardView::progress($overviewPlanHtml,$projectUrl,$planningStatus)
  );
  $dashboardAttention=$attention;
  $activityCount=$planningStatus===null?null:array_sum($planningStatus['counts']);
  if ($overviewPlanLabel==='Niet vastgelegd' && $activityCount===0) $dashboardAttention[]='Projectplanning ontbreekt.';
  if ($financeVisible && $budget===null) $dashboardAttention[]='Vastgestelde werkbegroting ontbreekt of is niet beschikbaar.';
  if ($position!==null && $position['mixed_count']>0) $dashboardAttention[]='Betaaltoerekening van gedeelde facturen is niet vastgesteld.';
  if (isset($team) && $team===[]) $dashboardAttention[]='Nog geen actieve projectteamleden toegewezen.';
  if ($planningStatus!==null && $planningStatus['overdue']>0) $dashboardAttention[]=$planningStatus['overdue'].' actieve planningsactiviteiten voorbij de einddatum.';
  if ($budget!==null && $visibleCostTotal!==null && $visibleCostTotal>$budget) $dashboardAttention[]='Zichtbare geboekte kosten overschrijden de werkbegroting.';
  if ($budgetHours!==null && $approved!==null && function_exists('bccomp') && bccomp((string)$approved,bcmul($budgetHours,'3600',4),4)>0) $dashboardAttention[]='Goedgekeurde uren overschrijden het vastgestelde urenbudget.';
  if($budgetHours!==null&&$actualTime!==null&&function_exists('bccomp')&&bccomp((string)$actualTime['net_seconds'],bcmul($budgetHours,'3600',4),4)>0)
    $dashboardAttention[]='Netto klokuren in de nacalculatie overschrijden het vastgestelde urenbudget.';
  if (($bookedCosts['manual_labor_entries']??0)>0 || ($bookedCosts['legacy_hours_entries']??0)>0) $dashboardAttention[]='Arbeidsboekingen uit verschillende kostenbronnen reconciliëren.';
  $attentionBlock=$dashboardAttention===[]?'<p class="project-muted">Geen signalen in de beschikbare bronnen.</p>':'<ul>';
  foreach ($dashboardAttention as $item) $attentionBlock.='<li>'.$escape($item).'</li>';
  if ($dashboardAttention!==[]) $attentionBlock.='</ul>';
  $dashboardPlanHtml = '<p>Planning nog niet beschikbaar.</p>';
  if ($planningStatus !== null) {
    try {
      $dashboardPlanRows = $db->prepare('SELECT a.code,a.title,a.status,a.starts_at,a.ends_at,pe.after_json AS progress_evidence FROM office_project_plan_activities a INNER JOIN office_project_wbs_nodes w ON w.project_id=a.project_id AND w.id=a.wbs_node_id LEFT JOIN office_project_plan_events pe ON pe.project_id=a.project_id AND pe.activity_id=a.id AND pe.revision_after=a.revision AND pe.event_type=\'progress_recorded\' WHERE a.project_id=? ORDER BY a.starts_at,a.code,a.id LIMIT 201');
      $dashboardPlanRows->execute([(int)$projectId]);
      $dashboardActivities = $dashboardPlanRows->fetchAll(PDO::FETCH_ASSOC);
      if (count($dashboardActivities)>200) {
        $dashboardPlanHtml = '<p>Meer dan 200 activiteiten. Open de volledige basisplanning.</p>';
      } else {
        require_once dirname(__DIR__).'/src/Project/OfficeProjectPlanningGantt.php';
        $dashboardPlanHtml = \Brebo\Office\Project\OfficeProjectPlanningGantt::render($dashboardActivities);
      }
    } catch (\Throwable $error) {
      error_log('Office project overview planschema unavailable: '.$error::class);
    }
  }
  $communicationHtml='<section class="project-panel" aria-label="Projectcommunicatie"><h3>Communicatie</h3>';
  $communicationHtml.='<h4>OnSite · nog te beoordelen</h4>';
  if ($onsiteReportsAvailable) {
    try {
      $communicationRows=\Brebo\Office\Inzet\OnSiteProjectReportRuntime::reports($db)->overviewForManager((int)$operator->operatorId,(int)$projectId);
      $communicationKinds=['progress'=>'Projectmelding','question'=>'Vraag','defect'=>'Gebrek','safety'=>'Veiligheid','material_request'=>'Materiaalaanvraag','ready'=>'Gereedmelding'];
      if ($communicationRows===[]) $communicationHtml.='<p>Geen meldingen te beoordelen.</p>';
      else {
        $communicationHtml.='<ul>';
        foreach(array_slice($communicationRows,0,5) as $row) {
          $communicationHtml.='<li><a href="'.$escape('/office-test/projecten/onsite-meldingen?id='.(int)$projectId.'#melding-'.$row['event_id']).'">'.$escape(($communicationKinds[$row['kind']]??$row['kind']).' · '.$row['display_name']).'</a> · '.$escape($row['received_at']).' UTC</li>';
        }
        $communicationHtml.='</ul>';
        if(count($communicationRows)>5)$communicationHtml.='<p>Meer meldingen in OnSite.</p>';
      }
      $communicationHtml.='<p>'.$onsiteReportsLink.'</p>';
    } catch (\Throwable $error) {
      $communicationHtml.='<p>OnSite-meldingen tijdelijk niet beschikbaar.</p>';
      error_log('Office project communication OnSite unavailable: '.$error::class);
    }
  } else $communicationHtml.='<p>OnSite-overzicht niet beschikbaar voor deze projectcontext.</p>';
  $communicationHtml.='<h4>Recente gekoppelde projectmail</h4>';
  require_once dirname(__DIR__).'/src/Mail/OfficeProjectMailDossier.php';
  if (\Brebo\Office\Mail\OfficeProjectMailDossier::enabled()
      && \Brebo\Office\Intake\OfficeNavigation::routeAvailable('/office-test/email')) {
    try {
      $communicationMail=(new \Brebo\Office\Mail\OfficeProjectMailDossier($db))->linked((string)$operator->operatorId,(int)$projectId);
      if($communicationMail===[])$communicationHtml.='<p>Geen toegankelijke gekoppelde berichten.</p>';
      else {
        $communicationHtml.='<ul>';
        foreach(array_slice($communicationMail,0,5) as $row) {
          $communicationHtml.='<li><a href="'.$escape('/office-test/email?inspect_mail='.(int)$row['id'].'#mailbord').'">'.$escape(trim((string)$row['subject'])?:'(Geen onderwerp)').'</a> · '.$escape($row['sender']).' · '.$escape($row['received_at']).'</li>';
        }
        $communicationHtml.='</ul>';
      }
      $communicationHtml.='<p><a href="'.$escape($projectUrl.'&tab=dossier&category=email').'">Alle gekoppelde projectmail</a></p>';
    } catch (\Throwable $error) {
      $communicationHtml.='<p>Projectmail tijdelijk niet beschikbaar.</p>';
      error_log('Office project communication mail unavailable: '.$error::class);
    }
  } else $communicationHtml.='<p>Projectmail nog niet beschikbaar.</p>';
  $communicationHtml.='</section>';
  $projectAllocationHtml='';
  if($financeVisible&&is_array($workBudgetView??null)&&!empty($workBudgetView['cost_lines'])){
    try{
      $allocation=\Brebo\Office\Dashboard\OfficePortfolioFinance::distribution([['currency'=>'EUR','vat_basis'=>'excluding','lines'=>$workBudgetView['cost_lines']]]);
      $projectAllocationHtml='<section class="project-panel">'.\Brebo\Office\Dashboard\OfficeMainKpiView::allocation($allocation).'</section>';
    }catch(Throwable $ignored){}
  }
  $purchaseInvoiceReconciliation=null;

  if (
      $financeVisible
      && isset($workBudgetView)
      && is_array($workBudgetView)
      && getenv('OFFICE_BASE_PATH')==='/office-test'
      && getenv('OFFICE_TEST_PURCHASE_INVOICE_RECONCILIATION_ENABLED')==='enabled'
  ) {
      try {
          require_once dirname(__DIR__).'/src/Finance/Center/Ledger.php';
          require_once dirname(__DIR__).'/src/WorkingBudget/PurchaseInvoiceDashboardReader.php';

          $purchaseInvoiceActor = (string)$operator->operatorId;
          $purchaseInvoiceProject = (int)$projectId;

          $purchaseInvoiceProjectAccess =
              new \Brebo\Office\Project\OfficeNativeProjectAccess($db);

          $purchaseInvoiceReader =
              new \Brebo\Office\WorkingBudget\PurchaseInvoiceDashboardReader(
                  $db,
                  $purchaseInvoiceActor,
                  static function(
                      string $actor,
                      string $type,
                      string $context,
                      string $action
                  ) use (
                      $purchaseInvoiceActor,
                      $purchaseInvoiceProject,
                      $purchaseInvoiceProjectAccess
                  ): bool {
                      return
                          $actor === $purchaseInvoiceActor &&
                          $type === 'project' &&
                          $context === (string)$purchaseInvoiceProject &&
                          $action === 'read' &&
                          $purchaseInvoiceProjectAccess->canRead(
                              (int)$actor,
                              $purchaseInvoiceProject
                          );
                  }
              );

          $purchaseInvoiceReconciliation =
              $purchaseInvoiceReader->read((int)$projectId);

      } catch (\Throwable $error) {
          $purchaseInvoiceReconciliation=null;

          error_log(
              'Office purchase invoice reconciliation unavailable: '
              .$error::class
          );
      }
  }

  $scenarioHtml=$financeVisible && isset($workBudgetView) && is_array($workBudgetView)
    ? $dashboardView::costScenario(
        $budget,
        $visibleCostTotal,
        $workBudgetView['kpis']['awarded_cents']??null,
        $contract,
        $purchaseInvoiceReconciliation
      )
    : '';
  $dashboardDetails=$dashboardView::details(
    $dashboardPlanHtml.$communicationHtml.$chartContent.$scenarioHtml.$projectAllocationHtml
  );
  $dashboardHtml=$dashboardView::layout(
    $metrics,$dashboardDetails,
    '<p>'.$escape($activityCount>0 ? $activityCount.' WBS-planningsactiviteiten' : $overviewPlanLabel).'</p><p><a href="'.$escape($projectUrl.'&tab=planning').'">Planning openen</a> · <a href="'.$escape($projectUrl.'&tab=uitvoering').'">Uitvoering</a></p>',
    $attentionBlock.'<p><a href="'.$escape($projectUrl.'&tab=werkvoorbereiding').'">Kickstart en controles openen</a></p>',
    $projectBuildingContext,
    $overviewTeamHtml.'<p><a href="'.$escape($projectUrl.'&tab=arbeid-inzet').'">Arbeid openen</a></p>'
  );
  $projectBuildingContext='';
}

require_once dirname(__DIR__) . '/src/Intake/OfficeNavigation.php';
if (\Brebo\Office\Intake\OfficeNavigation::financeVisible()) {
  $financialSectionHtml .= '<p><a href="' . $escape(
    \Brebo\Office\Intake\OfficeMount::basePath()
    . '/finance?project_id=' . (int)$projectId
  ) . '">Financiële administratie van dit project openen</a></p>';
}
$projectDocumentLinks = '<div class="project-related-actions"><a href="' . $escape(\Brebo\Office\Intake\OfficeMount::route('documenten', ['project_id' => (int)$projectId])) . '">Projectdocumenten</a> <a href="' . $escape(\Brebo\Office\Intake\OfficeMount::route('documenten/nieuw', ['project_id' => (int)$projectId])) . '">Nieuw document</a></div>';
$projectDossierHtml = '';
$purchaseSectionHtml = '';
$salesSectionHtml = '';
$vgmSectionHtml = '';
$extraWorkHtml = '';
if ($simpleWorkspace) {
  $financeLink = '';
  if (is_array($financeContracts) && \Brebo\Office\Intake\OfficeNavigation::financeVisible()) {
    $financeLink = '<p><a href="'.$escape(\Brebo\Office\Intake\OfficeMount::route('finance', ['project_id'=>(int)$projectId])).'">Financiële administratie van dit project openen</a></p>';
  }
  $governanceLink = static function(string $route, string $label) use ($projectId, $escape): string {
    if (getenv('OFFICE_TEST_GOVERNANCE_ENABLED') !== 'enabled'
        || getenv('OFFICE_TEST_GOVERNANCE_SCHEMA_VERIFIED') !== 'enabled'
        || !\Brebo\Office\Intake\OfficeNavigation::routeAvailable('/office-test/'.$route)) return '';
    return '<p><a href="'.$escape(\Brebo\Office\Intake\OfficeMount::route($route, ['project_id'=>(int)$projectId])).'">'.$escape($label).'</a></p>';
  };
  $purchaseLink = $governanceLink('inkoop','Inkoopdossier: aanvragen, opdrachten en leveranciers');
  $riskLink = $governanceLink('risicos','Risicodossier openen');
  $qualityLink = $governanceLink('kwaliteit','Kwaliteitsregister openen');
  $dossierRegister='';
  if (in_array($activeTab,['dossier','vgm','extra-werk'],true)) {
    try {
      require_once dirname(__DIR__).'/src/Project/OfficeProjectDossier.php';
      $types=\Brebo\Office\Project\OfficeProjectDossier::forTab($activeTab);
      $selected=is_string($_GET['category']??null)&&isset($types[$_GET['category']])?$_GET['category']:'';
      $search=is_string($_GET['q']??null)?substr(trim($_GET['q']),0,120):'';
      $dossierService=new \Brebo\Office\Project\OfficeProjectDossier($db,
        new \Brebo\Office\Documents\OfficePrivateFileStorage((string)getenv('OFFICE_DOCUMENT_STORAGE_ROOT')));
      $rows=$dossierService->list((int)$operator->operatorId,(int)$projectId,$activeTab,$selected,$search);
      $dossierRegister=(($_GET['dossier_saved']??'')==='1'?'<p role="status">Registratie opgeslagen.</p>':'')
        .\Brebo\Office\Project\OfficeProjectDossier::render((int)$projectId,$activeTab,$csrfToken,$canManage,$rows,$selected,$search);
    } catch (\Throwable $dossierError) {
      error_log('Office project dossier register unavailable: '.$dossierError::class);
      $dossierRegister='<p role="status">Het bestaande private documentregister of de opslag is tijdelijk niet beschikbaar.</p>';
    }
  }
  $projectMailHtml='';
  $mailCategory=is_string($_GET['category']??null)?$_GET['category']:'';
  if ($activeTab==='dossier' && in_array($mailCategory,['','email','communicatie'],true)) {
    require_once dirname(__DIR__).'/src/Mail/OfficeProjectMailDossier.php';
    if (\Brebo\Office\Mail\OfficeProjectMailDossier::enabled()
        && \Brebo\Office\Intake\OfficeNavigation::routeAvailable('/office-test/email')) {
      try {
        $mailDossier=new \Brebo\Office\Mail\OfficeProjectMailDossier($db);
        $mailQuery=$canManage && is_string($_GET['mail_q']??null) ? mb_substr(trim($_GET['mail_q']),0,120) : '';
        $projectMailHtml=(($_GET['mail_saved']??'')==='1'?'<p role="status">Mailkoppeling bijgewerkt.</p>':'')
          .\Brebo\Office\Mail\OfficeProjectMailDossier::render((int)$projectId,$csrfToken,$canManage,
            $mailDossier->linked((string)$operator->operatorId,(int)$projectId),
            $mailQuery!==''?$mailDossier->candidates((string)$operator->operatorId,(int)$projectId,$mailQuery):[],$mailQuery);
      } catch (\Throwable $mailError) {
        error_log('Office project mail dossier unavailable: '.$mailError::class);
        $projectMailHtml='<p role="status">Projectmail tijdelijk niet beschikbaar.</p>';
      }
    } else {
      $projectMailHtml='<p class="project-muted">Projectmail: bestaande mail- en contextkoppelingen nog niet geactiveerd of beschikbaar.</p>';
    }
  }
  $dossierCategoryNav='';
  $dossierSpeechNotice='';
  if (in_array($activeTab,['dossier','vgm'],true)) {
    require_once dirname(__DIR__).'/src/Project/OfficeProjectDossier.php';
    $dossierCategoryNav=\Brebo\Office\Project\OfficeProjectDossier::categoryNavigation((int)$projectId,$activeTab,$selected??'',$search??'',false);
    if ($activeTab==='dossier') {
      $dossierSpeechNotice=\Brebo\Office\Project\OfficeProjectDossier::speechNotice((int)$projectId,$selected??'',$onsiteReportsAvailable,$canManageTestReports);
    }
  }
  $projectDossierHtml = '<section class="project-panel"><h2>Dossier</h2><p>Alle projectgebonden documenten, notities en bestanden op één plaats.</p>'
    .$dossierCategoryNav.$dossierSpeechNotice.$dossierRegister.$projectMailHtml.$qualityLink
    .'<p><a href="'.$escape($projectUrl.'&tab=oplevering').'">Restpunten en opleverrapportages</a></p>'
    .($activeTab==='dossier'?'<details class="project-dossier-tools"><summary>Opdrachtgever en projectomschrijving</summary>'.$overviewCrmHtml.$overviewScopeHtml.'</details>':'').($reportLinks!==''?'<nav class="project-tool-links" aria-label="Rapportages">'.$reportLinks.'</nav>':'')
    .(isset($managerLink)?'<p>Vergaderverslagen en projectbegeleiding: '.$managerLink.'</p>':'')
    .'<p class="project-muted">E-mails en opnamen kunnen ook als bestand worden vastgelegd. Nieuwe koppelingen met bestaande werkmail vereisen een bevestiging. Opname en transcriptie in het dossier zelf zijn nog niet aangesloten. Gebruik de OnSite-functie bovenaan voor communicatie met de werkvloer.</p></section>';
  $projectPurchaseInvoices='';
  $projectSalesInvoices='';
  if (in_array($activeTab,['inkoop','verkoop'],true) && \Brebo\Office\Intake\OfficeNavigation::financeVisible()) {
    if ($activeTab==='inkoop' && getenv('OFFICE_FINANCE_CENTER_ENABLED')==='enabled'
        && \Brebo\Office\Intake\OfficeNavigation::routeAvailable('/office-test/finance/administratie')) {
      try {
        require_once dirname(__DIR__).'/src/Finance/OfficeFinanceAccess.php';
        require_once dirname(__DIR__).'/src/Finance/Center/Ledger.php';
        $purchaseLedger=new \Brebo\Office\Finance\Center\Ledger($db,(string)$operator->operatorId);
        $projectPurchaseInvoices=\Brebo\Office\Project\OfficeProjectWorkspace::purchaseInvoices($purchaseLedger->projectPurchases((int)$projectId));
      } catch (\Throwable $error) {
        error_log('Office project purchase invoices unavailable: '.$error::class);
        $projectPurchaseInvoices='<p>Inkoopfacturen tijdelijk niet beschikbaar.</p>';
      }
    }
    if ($activeTab==='verkoop' && getenv('OFFICE_SALES_ENABLED')==='enabled' && getenv('OFFICE_SALES_SCHEMA_VERIFIED')==='enabled'
        && \Brebo\Office\Intake\OfficeNavigation::routeAvailable('/office-test/finance/verkoop')) {
      try {
        require_once dirname(__DIR__).'/src/Sales/OfficeSalesService.php';
        $salesService=new \Brebo\Office\Sales\OfficeSalesService($db,(string)$operator->operatorId);
        $salesAccess=new \Brebo\Office\Finance\OfficeFinanceAccess($db,(string)$operator->operatorId);
        $termLink=$salesAccess->allows('draft_edit')
          ? '<a href="/office-test/finance/verkoop?terms=1&amp;project_id='.(int)$projectId.'">Factureren vanuit een projecttermijn</a> · '
          : '';
        $projectSalesInvoices=\Brebo\Office\Project\OfficeProjectWorkspace::salesInvoices($salesService->list((int)$projectId))
          .'<p>'.$termLink.'<a href="/office-test/finance/verkoop">Verkoopfacturen openen</a></p>';
      } catch (\Throwable $error) {
        error_log('Office project sales invoices unavailable: '.$error::class);
        $projectSalesInvoices='<p>Verkoopfacturen tijdelijk niet beschikbaar.</p>';
      }
    }
  }
  $purchaseSectionHtml = '<section class="project-panel"><h2>Inkoop</h2><p>Inkoopopdrachten, leveringen, verplichtingen en kosten.</p>'
    .($purchaseLink!==''?$purchaseLink:'<p>Inkoopdossier niet geactiveerd of beschikbaar.</p>')
    .($procurementHtml!==''?$procurementHtml:'<p>Projectverplichtingen niet beschikbaar vanuit de gecontroleerde financiële bron.</p>')
     .$projectPurchaseInvoices.$financeLink.'<p><a href="'.$escape($projectUrl.'&tab=werkbegroting').'">Materialen en leveringen in de werkbegroting</a></p></section>';
  $salesSectionHtml = '<section class="project-panel" id="project-verkoop"><h2>Verkoop</h2><p>Contract, termijnen, meer- en minderwerk en projectfacturen.</p>'
     .$financeHtml.$projectSalesInvoices.$financeLink.'</section>';
  $vgmSectionHtml = '<section class="project-panel"><h2>VGM</h2><p>Veiligheid, gezondheid en milieu.</p>'.$dossierCategoryNav
    .($riskLink!==''?$riskLink:'<p>Risicodossier niet geactiveerd of beschikbaar.</p>')
    .$dossierRegister
    .'<p class="project-muted">VGM-documentatie en meldingen worden vastgelegd; een registratie is geen veiligheidsvrijgave of afgeronde incidentafhandeling.</p></section>';
  $extraWorkHtml = '<section class="project-panel"><h2>Extra werk</h2><p>Signaleer aanvullende werkzaamheden en bepaal of de kosten verrekenbaar zijn.</p>'
    .'<p><a href="'.$escape($projectUrl.'&tab=verkoop').'">Meer- en minderwerk beoordelen bij Verkoop</a></p>'
    .$dossierRegister.'<p class="project-muted">Signaalregistraties zijn nog niet financieel goedgekeurd. Beoordeel en begroot verrekenbaar werk bij Verkoop; interne kosten blijven in de bestaande werkbegrotingsketen.</p></section>';
  // Budget keeps the procurement comparison and locked baseline; sales keeps contract forms.
  $financialSectionHtml = '<section class="project-panel" aria-label="Budgetcontrole">'.$procurementHtml
    .'<p><a href="'.$escape($projectUrl.'&tab=verkoop').'">Contract, termijnen en meer- en minderwerk</a></p></section>';
  $workBudgetTabHtml .= '<p><a href="'.$escape($projectUrl.'&tab=inkoop').'">Inkoop openen</a></p>';
  // Context-specific tools replace the generic "Meer onderdelen" menu.
  $dossierTools = '';
  if ($activeTab==='werkvoorbereiding' && $processFormLink!=='') {
    $workbenchHtml.='<nav class="project-tool-links" aria-label="Werkvoorbereiding">'.$processFormLink.'</nav>';
  }
  if ($activeTab==='uitvoering' && $qualityToolLink!=='') {
    $executionHtml.='<nav class="project-tool-links" aria-label="Uitvoeringscontrole">'.$qualityToolLink.'</nav>';
  }
  if (!in_array($activeTab,['gebouwen','uitvoering'],true)) $inspectionActions = '';
} else {
  $financialSectionHtml .= '</div>';
}
$awardNumber=null;
try {
    require_once dirname(__DIR__).'/src/Crm/OfficeOrderNumbers.php';
    $awardNumber=\Brebo\Office\Crm\OfficeOrderNumbers::directAward($db,(int)$projectId);
} catch (PDOException $e) {
    error_log('Office project order number lookup unavailable');
}

// Header stays compact; financial source details belong in their own project views.
$projectHeadingHtml = $simpleWorkspace
  ? \Brebo\Office\Project\OfficeProjectWorkspace::heading(
      (string)($project['title']??'Project '.$projectId),(string)($project['code']??''),(int)$projectId,
      (string)($statusLabel??'Onbekend'),$awardNumber!==null?(string)$awardNumber:null)
      .\Brebo\Office\Project\OfficeProjectWorkspace::phaseChevron((string)($project['status']??''))
  : '<div id="project-gegevens"><h1>' . $escape((string) ($project['title'] ?? 'Project ' . $projectId)) . '</h1>' . $contractPriceHtml . '<div class="project-identity">'.($awardNumber ? '<div><small>Gunningsnummer</small><strong>'.$escape($awardNumber).'</strong></div>' : '').'<div><small>Projectnummer</small><strong>' . (int) $project['id'] . '</strong></div><div><small>Code</small><strong>' . $escape((string) ($project['code'] ?? '')) . '</strong></div><div><small>Status</small><strong>' . $escape((string) ($statusLabel ?? 'Onbekend')) . '</strong></div></div></div>';
$projectContractSourceHtml=$simpleWorkspace && in_array($activeTab,['werkbegroting','verkoop'],true) && $contractPriceHtml!==''
  ? '<details class="project-dossier-tools project-contract-source"><summary>Contractbron en controle</summary>'.$contractPriceHtml.'</details>' : '';

// Keep the existing inline delivery outside Office-test until its asset route is released.
$projectStyles = \Brebo\Office\Intake\OfficeMount::isTest()
  ? '<link rel="stylesheet" href="/office-test/assets/office-project.css"><link rel="stylesheet" href="/office-test/assets/office-forms.css"><link rel="stylesheet" href="/office-test/assets/office-dashboard.css">'
  : '<style>' . (string)file_get_contents(dirname(__DIR__).'/resources/office-project.css') . '</style>';

echo '<!doctype html><html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Project - BREBO Office</title>' . $projectStyles . '</head><body class="office-project-page"><div class="office-shell"><aside class="office-sidebar"><div class="office-brand">BREBO Office</div><nav aria-label="Hoofdnavigatie"><a class="office-side-item" href="' . $escape($homeUrl) . '">Overzicht</a><a class="office-side-item" aria-current="page" href="' . $escape(\Brebo\Office\Intake\OfficeMount::basePath() . '/projecten') . '">Projecten</a><a class="office-side-item" href="' . $escape($projectUrl . '&tab=arbeid-inzet') . '">Arbeid &amp; Inzet</a></nav></aside><main><p><a href="' . $escape($simpleWorkspace ? \Brebo\Office\Intake\OfficeMount::basePath().'/projecten' : $homeUrl) . '">' . ($simpleWorkspace?'← Projecten':'← Mijn werkplek') . '</a></p><section>' . $projectHeadingHtml . ($simpleWorkspace && $onsiteReportsAvailable ? '<nav class="project-tool-links" aria-label="Projectfuncties"><a class="project-onsite-action" href="/office-test/projecten/onsite-meldingen?id='.(int)$projectId.'">OnSite · Communicatie</a></nav>' : '') . $projectBuildingContext . $dossierNav . $inspectionActions . $projectContractSourceHtml . ($simpleWorkspace ? '' : $projectDocumentLinks) . $dossierTools . ($activeTab === 'overzicht' ? $dashboardHtml : '') . ($activeTab === 'gebouwen' ? '<div id="project-gebouwen">' . ($simpleWorkspace && $progressGraph!==''?'<section class="project-panel"><h3>Woningverdeling</h3>'.$progressGraph.'</section>':'') . $buildingHtml . $housingHtml . $totalsHtml . $formHtml . '</div>' : '') . ($activeTab === 'werkvoorbereiding' ? $workbenchHtml : '') . ($activeTab === 'uitvoering' ? $executionHtml . ($simpleWorkspace ? '' : $breakdownHtml) : '') . ($activeTab === 'oplevering' ? $handoverHtml : '') . ($activeTab === 'arbeid-inzet' ? $arbeidInzetHtml : '') . ($activeTab === 'werkbegroting' ? $workBudgetTabHtml . $financialSectionHtml : '') . ($activeTab === 'wbs-rbs' ? $breakdownHtml : '') . ($activeTab === 'planning' ? $planningHtml : '') . ($activeTab === 'inkoop' ? $purchaseSectionHtml : '') . ($activeTab === 'verkoop' ? $salesSectionHtml : '') . ($activeTab === 'dossier' ? $projectDossierHtml : '') . ($activeTab === 'vgm' ? $vgmSectionHtml : '') . ($activeTab === 'extra-werk' ? $extraWorkHtml : '')
  . ($activeTab === 'werkvoorbereiding' && \Brebo\Office\Intake\OfficeMount::isTest()
      && getenv('OFFICE_TEST_ENGINEERING_ENABLED') === 'enabled'
      ? (static function () use ($db, $projectId, $canManage, $buildings, $csrfToken): string {
          try {
            require_once dirname(__DIR__) . '/src/Engineering/OfficeEngineeringProjectPanel.php';
            $panel = \Brebo\Office\Engineering\OfficeEngineeringProjectPanel::forAuthorizedProject(
              $db, (int) $projectId, true
            );
            if ($canManage) {
              $csrf = $_COOKIE['office_project_csrf'] ?? null;
              if (is_string($csrf) && strlen($csrf) === 64 && ctype_xdigit($csrf)) {
                require_once dirname(__DIR__) . '/src/Engineering/OfficeEngineeringAnswerApprovalView.php';
                $panel .= \Brebo\Office\Engineering\OfficeEngineeringAnswerApprovalView::render(
                  $db, (int) $projectId, $csrfToken,
                  \Brebo\Office\Intake\OfficeMount::basePath().'/projecten/detail?id='.(int)$projectId.'&tab=werkvoorbereiding'
                );
                require_once dirname(__DIR__) . '/src/Engineering/OfficeEngineeringReview.php';
                require_once dirname(__DIR__) . '/src/Engineering/OfficeEngineeringDraftFormView.php';
                $panel .= \Brebo\Office\Engineering\OfficeEngineeringDraftFormView::render(
                  (int) $projectId, $csrf,
                  \Brebo\Office\Intake\OfficeMount::basePath().'/projecten/detail?id='.(int)$projectId.'&tab=werkvoorbereiding',
                  $buildings
                );
              }
            }
            return $panel;
          } catch (\Throwable $engineeringError) {
            error_log('office_engineering_panel_unavailable: ' . $engineeringError::class);
            return '<section aria-label="Engineeringcontrole"><h2>Engineeringcontrole</h2>'
              . '<p>Engineeringgegevens tijdelijk niet beschikbaar.</p></section>';
          }
        })()
      : '')
  . '</section></main></div></body></html>';
