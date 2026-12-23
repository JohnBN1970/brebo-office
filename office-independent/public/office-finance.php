<?php

declare(strict_types=1);

header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
$financeScriptNonce = base64_encode(random_bytes(18));
header("Content-Security-Policy: default-src 'none'; script-src 'nonce-" . $financeScriptNonce . "'; style-src 'self' 'unsafe-inline'; img-src 'self'; frame-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
if (!in_array(($_SERVER['REQUEST_METHOD'] ?? ''), ['GET', 'POST'], true)) {
  header('Allow: GET, POST');
  http_response_code(405);
  exit;
}
if (getenv('OFFICE_FINANCE_ENABLED') !== 'enabled'
  || getenv('OFFICE_FINANCE_SCHEMA_VERIFIED') !== 'enabled'
  || getenv('OFFICE_CRM_SESSION_MODE') !== 'enabled') {
  http_response_code(503);
  exit('Finance is nog niet beschikbaar.');
}
$host = $_SERVER['HTTP_HOST'] ?? '';
$allowedHost = getenv('OFFICE_PUBLIC_HOST');
if (!is_string($allowedHost) || $allowedHost === '' || !hash_equals($allowedHost, (string)$host)
  || empty($_SERVER['HTTPS']) || $_SERVER['HTTPS'] === 'off') {
  http_response_code(403);
  exit;
}
try {
  foreach (['OfficeMount.php','WebsiteCrmOperatorContext.php','WebsiteCrmOperatorSessionProviderInterface.php','WebsiteOfficeCrmSessionRepository.php','WebsiteOfficeCrmCookieSessionProvider.php'] as $file) {
    require_once dirname(__DIR__) . '/src/Intake/' . $file;
  }
  require_once dirname(__DIR__) . '/src/Finance/bootstrap.php';
  require_once dirname(__DIR__) . '/src/Finance/OfficeFinancePrivateStorageRoot.php';
  $db = new PDO(getenv('OFFICE_INTAKE_PDO_DSN') ?: '', getenv('OFFICE_INTAKE_DB_USER') ?: '', getenv('OFFICE_INTAKE_DB_PASSWORD') ?: '', [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
  $operator = (new \Brebo\Office\Intake\WebsiteOfficeCrmCookieSessionProvider(new \Brebo\Office\Intake\WebsiteOfficeCrmSessionRepository($db), $_COOKIE, time()))->currentOperator();
  if ($operator === null) {
    header('Location: ' . \Brebo\Office\Intake\OfficeMount::route('inloggen'), true, 302);
    exit;
  }
  $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
  if ($method === 'POST' && !in_array(($officeFinanceView ?? ''), ['invoice', 'new', 'draft', 'dossier','payments'], true)) {
    http_response_code(405);
    exit('Upload alleen op de factuurpagina.');
  }
  if (session_status() !== PHP_SESSION_ACTIVE) {
    session_name('brebo_finance_upload_test');
    session_set_cookie_params(['secure'=>true,'httponly'=>true,'samesite'=>'Strict','path'=>'/office-test']);
    session_start();
  }
  if (!isset($_SESSION['finance_upload_csrf'])) $_SESSION['finance_upload_csrf'] = bin2hex(random_bytes(32));
  $view = $officeFinanceView ?? 'dashboard';
  if (!in_array($view, ['dashboard','payments','invoice','new','draft','dossier'], true)) throw new \OutOfBoundsException();
  $invoiceId = null;
  if ($view === 'invoice') {
    $invoiceId = filter_var($_GET['id'] ?? '', FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
    if ($invoiceId === false) throw new \OutOfBoundsException();
  }
  $projectId = null;
  if (isset($_GET['project_id'])) {
    $projectId = filter_var($_GET['project_id'], FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
    if ($projectId === false) throw new \OutOfBoundsException();
  }
  if ($view === 'draft') {
    // Native private drafts require Office ACL, not a legacy invoice source.
    $access = new \Brebo\Office\Finance\OfficeFinanceAccess($db, $operator->operatorId);
    if (!$access->allows()) throw new \DomainException('Finance access required');
    if ($projectId !== null && !in_array($projectId, array_map(static fn(array $p): int => (int)$p['office_project_id'], $access->draftProjects()), true)) throw new \OutOfBoundsException('Project unavailable');
  }
  if ($method === 'POST' && $view === 'dossier') {
    if (!\Brebo\Office\Intake\OfficeMount::isTest()
        || !isset($_POST['csrf'])
        || !is_string($_POST['csrf'])
        || !hash_equals((string)$_SESSION['finance_upload_csrf'], $_POST['csrf'])
        || !in_array(($_POST['action'] ?? ''), ['save_header', 'save_lines', 'create_question', 'reply_question'], true)) {
      http_response_code(403);
      exit('Conceptwijziging geweigerd.');
    }

    $dossierId = filter_var(
      $_GET['id'] ?? '',
      FILTER_VALIDATE_INT,
      ['options' => ['min_range' => 1]]
    );
    if ($dossierId === false) {
      throw new \OutOfBoundsException('Ongeldig factuurdossier');
    }

    if ($_POST['action'] === 'create_question') {
      (new \Brebo\Office\Finance\OfficeFinanceDraftRegister($db))
        ->findVisible($operator->operatorId, (int)$dossierId);

      $access = new \Brebo\Office\Finance\OfficeFinanceAccess(
        $db, $operator->operatorId
      );
      if (!$access->allows('draft_edit')) {
        throw new \DomainException('Geen recht om vragen te stellen');
      }

      require_once dirname(__DIR__) . '/src/Questions/OfficeConversationAccess.php';
      require_once dirname(__DIR__) . '/src/Questions/OfficeFinanceConversationAccess.php';
      require_once dirname(__DIR__) . '/src/Questions/OfficeQuestionService.php';

      (new \Brebo\Office\Questions\OfficeQuestionService(
          $db,
          \Brebo\Office\Questions\OfficeFinanceConversationAccess::create($db)
        ))
        ->create(
          $operator->operatorId,
          'finance',
          'invoice',
          (int)$dossierId,
          (string)($_POST['subject'] ?? ''),
          (string)($_POST['message'] ?? ''),
          [(string)($_POST['recipient_id'] ?? '')],
          ($_POST['question_type'] ?? '') === 'blocking_question'
        );
    } elseif ($_POST['action'] === 'reply_question') {
      (new \Brebo\Office\Finance\OfficeFinanceDraftRegister($db))
        ->findVisible($operator->operatorId, (int)$dossierId);

      $access = new \Brebo\Office\Finance\OfficeFinanceAccess(
        $db, $operator->operatorId
      );

      if (!$access->allows('read')) {
        throw new \DomainException('Geen toegang tot factuurdossier');
      }

      $questionId = filter_var(
        $_POST['question_id'] ?? null,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
      );

      if ($questionId === false || $questionId === null) {
        throw new \DomainException('Ongeldige vraag');
      }

      require_once dirname(__DIR__) . '/src/Questions/OfficeConversationAccess.php';
      require_once dirname(__DIR__) . '/src/Questions/OfficeFinanceConversationAccess.php';
      require_once dirname(__DIR__) . '/src/Questions/OfficeQuestionService.php';

      (new \Brebo\Office\Questions\OfficeQuestionService(
          $db,
          \Brebo\Office\Questions\OfficeFinanceConversationAccess::create($db)
        ))
        ->reply(
          $operator->operatorId,
          'finance',
          'invoice',
          (int)$dossierId,
          (int)$questionId,
          (string)($_POST['message'] ?? '')
        );
    } elseif ($_POST['action'] === 'save_lines') {
      (new \Brebo\Office\Finance\OfficeFinanceDraftLineEditor($db))
        ->saveLines($operator->operatorId, (int)$dossierId, $_POST);
    } else {
      (new \Brebo\Office\Finance\OfficeFinanceDraftEditor($db))
        ->saveHeader($operator->operatorId, (int)$dossierId, $_POST);
    }

    header(
      'Location: ' . \Brebo\Office\Intake\OfficeMount::route(
        'finance/dossier',
        ['id' => (int)$dossierId, 'saved' => '1']
      ),
      true,
      303
    );
    exit;
  }

  if ($method === 'POST' && $view === 'draft') {
    if(!(new \Brebo\Office\Finance\OfficeFinanceAccess($db,$operator->operatorId))->allows('draft_edit'))throw new \DomainException();
    if (!\Brebo\Office\Intake\OfficeMount::isTest()
      || !hash_equals((string)$_SESSION['finance_upload_csrf'], (string)($_POST['csrf'] ?? ''))) throw new \DomainException();
    $draftId = $_GET['id'] ?? '';
    if (!is_string($draftId) || !preg_match('/^[a-f0-9]{32}$/D', $draftId)) throw new \OutOfBoundsException();
    try { $root = \Brebo\Office\Finance\OfficeFinancePrivateStorageRoot::resolve(false); }
    catch (\Throwable) { throw new \OutOfBoundsException(); }
    if (!is_string($root)) throw new \OutOfBoundsException();
    $metaFile = $root . '/' . $draftId . '.json';
    if (!is_file($metaFile) || is_link($metaFile)) throw new \OutOfBoundsException();
    $record = json_decode((string)file_get_contents($metaFile), true);
    if (!is_array($record) || ($record['id'] ?? '') !== $draftId || ($record['operator_id'] ?? null) != $operator->operatorId) throw new \OutOfBoundsException();
    $draftLock=\Brebo\Office\Finance\OfficeFinanceDraftExtraction::lock($root,$draftId);
    $record=\Brebo\Office\Finance\OfficeFinanceDraftExtraction::record($root,$draftId,(string)$operator->operatorId);
    $registration = new \Brebo\Office\Finance\OfficeFinanceNativeRegistration($db);
    if (($_POST['action'] ?? '') === 'register_native') {
      if (($_POST['confirm_original_eur'] ?? '') !== '1' || !is_string($_POST['review_token'] ?? null)) throw new \DomainException();
      try {
        $invoiceId = $registration->registerLocked((string)$operator->operatorId,$root,$draftId,$_POST['review_token']);
      } catch (\InvalidArgumentException $error) {
        header('Location: '.\Brebo\Office\Intake\OfficeMount::route('finance/concept',['id'=>$draftId,'registration'=>'blocked']),true,303);exit;
      }
      header('Location: '.\Brebo\Office\Intake\OfficeMount::route('finance/dossier',['id'=>$invoiceId]),true,303);exit;
    }
    if (\Brebo\Office\Finance\OfficeFinanceNativeSourceSchema::available($db)
        && $registration->registeredId((string)$operator->operatorId,$record)!==null) {
      header('Location: '.\Brebo\Office\Intake\OfficeMount::route('finance/concept',['id'=>$draftId]),true,303);exit;
    }
    if (($_POST['action'] ?? '') === 'extract') {
      try {
        \Brebo\Office\Finance\OfficeFinanceDraftExtraction::extractLocked($root,$record,\Brebo\Office\Finance\OfficeFinanceDraftExtraction::transport(...));
      } catch (\RuntimeException $error) {
        http_response_code(502);exit('Documentextractie mislukt; concept ongewijzigd.');
      }
      header('Location: '.\Brebo\Office\Intake\OfficeMount::route('finance/concept',['id'=>$draftId,'extracted'=>'1']),true,303);exit;
    }
    $fields = ['supplier_name'=>120,'invoice_number'=>80,'invoice_date'=>10,'due_date'=>10,'reference'=>160,'amount_inc_vat'=>30,'vat_amount'=>30];
    $review = [];
    foreach ($fields as $key=>$limit) {
      $value = trim((string)($_POST[$key] ?? ''));
      if (strlen($value) > $limit || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $value)) { http_response_code(400); exit('Ongeldige invoer.'); }
      if (in_array($key, ['invoice_date','due_date'], true) && $value !== '') {
        if (preg_match('/^(\\d{2})-(\\d{2})-(\\d{4})$/D', $value, $dateParts)) {
          if (!checkdate((int)$dateParts[2], (int)$dateParts[1], (int)$dateParts[3])) {
            http_response_code(400); exit('Ongeldige datum.');
          }
          $value = $dateParts[3] . '-' . $dateParts[2] . '-' . $dateParts[1];
        } elseif (!preg_match('/^(\\d{4})-(\\d{2})-(\\d{2})$/D', $value, $dateParts)
          || !checkdate((int)$dateParts[2], (int)$dateParts[3], (int)$dateParts[1])) {
          http_response_code(400); exit('Ongeldige datum.');
        }
      }
      if (in_array($key, ['amount_inc_vat','vat_amount'], true) && $value !== '' && !preg_match('/^\d{1,10}(?:[.,]\d{1,2})?$/D', $value)) { http_response_code(400); exit('Ongeldig bedrag.'); }
      $review[$key] = $value;
    }
    $lineRows = [];
    $lineCount = filter_var($_POST['line_count'] ?? 0, FILTER_VALIDATE_INT);
    if ($lineCount === false || $lineCount < 0 || $lineCount > 30) { http_response_code(400); exit('Ongeldig aantal factuurregels.'); }
    for ($i = 0; $i < $lineCount; $i++) {
      $description = trim((string)($_POST['line_description'][$i] ?? ''));
      $quantity = trim((string)($_POST['line_quantity'][$i] ?? ''));
      $unit = trim((string)($_POST['line_unit'][$i] ?? ''));
      $price = trim((string)($_POST['line_unit_price'][$i] ?? ''));
      $vat = trim((string)($_POST['line_vat_rate'][$i] ?? ''));
      $total = trim((string)($_POST['line_total'][$i] ?? ''));
      if ($description === '' && $quantity === '' && $unit === '' && $price === '' && $vat === '' && $total === '') continue;
      if (strlen($description) > 180 || strlen($unit) > 20 || preg_match('/[\\x00-\\x1F]/', $description . $unit)) { http_response_code(400); exit('Ongeldige factuurregel.'); }
      foreach ([$quantity, $price, $vat, $total] as $number) {
        if ($number !== '' && !preg_match('/^\\d{1,9}(?:[.,]\\d{1,3})?$/D', $number)) { http_response_code(400); exit('Ongeldig regelbedrag of aantal.'); }
      }
      // Calculate the line total from quantity and unit price when left blank.
      if ($quantity !== '' && $price !== '' && $total === '') {
        $total = number_format(round((float)str_replace(',', '.', $quantity) * (float)str_replace(',', '.', $price), 2), 2, '.', '');
      }
      if ($quantity !== '' && $price !== '' && $total !== '' && abs((float)str_replace(',', '.', $quantity) * (float)str_replace(',', '.', $price) - (float)str_replace(',', '.', $total)) > 0.03) {
        http_response_code(400); exit('Regeltotaal wijkt af van aantal maal prijs.');
      }
      $lineRows[] = ['description'=>$description, 'quantity'=>$quantity, 'unit'=>$unit,
        'unit_price'=>$price, 'vat_rate'=>$vat, 'line_total'=>$total];
    }
    $selectedProject = trim((string)($_POST['office_project_id'] ?? ''));
    $access = new \Brebo\Office\Finance\OfficeFinanceAccess($db, $operator->operatorId);
    $visibleProjects = $access->draftProjects();
    if ($selectedProject !== '') {
      if (!ctype_digit($selectedProject) || (int)$selectedProject < 1) throw new \DomainException();
      $authorized = false;
      foreach ($visibleProjects as $project) {
        if ((int)$project['office_project_id'] === (int)$selectedProject) { $authorized = true; break; }
      }
      if (!$authorized) throw new \DomainException();
    }
    $record['office_project_id'] = $selectedProject === '' ? null : (int)$selectedProject;
    $record['review'] = $review;
    $record['review_lines'] = $lineRows;
    require_once dirname(__DIR__) . '/src/Finance/OfficeFinanceDraftCompleteness.php';
    $record['status'] = \Brebo\Office\Finance\OfficeFinanceDraftCompleteness::isComplete($record)
      ? 'manual_review_complete'
      : 'manual_review_incomplete';
    $record['reviewed_at'] = gmdate('c');
    $record['reviewed_by'] = $operator->operatorId;
    $tmp = tempnam($root, '.review-');
    if ($tmp === false || file_put_contents($tmp, json_encode($record, JSON_THROW_ON_ERROR), LOCK_EX) === false) throw new RuntimeException('Opslaan mislukt');
    chmod($tmp, 0600);
    if (!rename($tmp, $metaFile)) throw new RuntimeException('Opslaan mislukt');
    header('Location: ' . \Brebo\Office\Intake\OfficeMount::route('finance/concept', ['id'=>$draftId,'saved'=>'1']), true, 303);
    exit;
  }
  if ($method === 'POST' && $view!=='payments') {
    // New native drafts require explicit finance edit permission and project scope.
    if ($view === 'new' && \Brebo\Office\Intake\OfficeMount::isTest()) {
      $access = new \Brebo\Office\Finance\OfficeFinanceAccess($db, $operator->operatorId);
      if (!$access->allows() || !$access->allows('draft_edit')) throw new \DomainException('Finance draft access required');
      if ($projectId !== null && !in_array($projectId, array_map(static fn(array $p): int => (int)$p['office_project_id'], $access->draftProjects()), true)) throw new \OutOfBoundsException('Project unavailable');
    } else {
      (new \Brebo\Office\Finance\OfficeFinanceApplication($db, \Brebo\Office\Finance\OfficeFinanceReadConnection::fromEnvironment(), getenv('OFFICE_FINANCE_TABLE_PREFIX') ?: ''))->read($operator->operatorId, $invoiceId, $projectId);
    }
    if (!\Brebo\Office\Intake\OfficeMount::isTest()
      || !hash_equals((string)$_SESSION['finance_upload_csrf'], (string)($_POST['csrf'] ?? ''))
      || (!(isset($_FILES['invoice_file']) && is_array($_FILES['invoice_file'])) && !($view==='new'&&in_array($_POST['action']??null,['import_mail','extract_batch'],true)))) {
      http_response_code(403);
      exit('Upload geweigerd.');
    }
    if ($view === 'new') {
      try { $root = \Brebo\Office\Finance\OfficeFinancePrivateStorageRoot::resolve(true); }
      catch (\Throwable) { http_response_code(503); exit('Private uploadopslag niet ingericht.'); }
      if (!is_string($root)) { http_response_code(503); exit('Private uploadopslag niet ingericht.'); }
      try{
        if(($_POST['action']??null)==='extract_batch'){
          $ids=$_POST['draft_ids']??null;
          if(!is_array($ids))throw new \InvalidArgumentException('Selecteer concepten.');
          $results=\Brebo\Office\Finance\OfficeFinanceExtractionQueue::enabled()
            ?\Brebo\Office\Finance\OfficeFinanceExtractionQueue::enqueue($root,(string)$operator->operatorId,$ids)
            :\Brebo\Office\Finance\OfficeFinanceDraftExtraction::batch($root,(string)$operator->operatorId,$ids,static fn(string $path,string $mime,string $filename):array=>\Brebo\Office\Finance\OfficeFinanceDraftExtraction::transport($path,$mime,$filename,12));
        }elseif(($_POST['action']??null)==='import_mail'){
          $ids=$_POST['mail_attachment_ids']??null;
          if(!is_array($ids))throw new \InvalidArgumentException('Selecteer mailbijlagen.');
          $results=(new \Brebo\Office\Finance\OfficeFinanceMailIntake($db))->import((string)$operator->operatorId,$ids,$root);
        }else{
        $rows=\Brebo\Office\Finance\OfficeFinanceUploadBatch::files($_FILES['invoice_file']);
        $expected=$_POST['expected_count']??'';
        if($expected!==''&&(!is_string($expected)||!ctype_digit($expected)||(int)$expected!==count($rows)))throw new \InvalidArgumentException('Niet alle geselecteerde bestanden ontvangen. Verklein de batch.');
        $results=\Brebo\Office\Finance\OfficeFinanceUploadBatch::store($rows,$root,(string)$operator->operatorId,is_uploaded_file(...),move_uploaded_file(...));
        }
      }catch(\InvalidArgumentException $e){http_response_code(400);exit(htmlspecialchars($e->getMessage(),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'));}
      $_SESSION['finance_upload_batch']=['actor'=>(string)$operator->operatorId,'rows'=>$results];
      header('Location: '.\Brebo\Office\Intake\OfficeMount::route('finance/nieuw',['uploaded'=>'1']),true,303);exit;
    }
    $file = $_FILES['invoice_file'];
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
      || !is_uploaded_file((string)($file['tmp_name'] ?? ''))
      || (int)($file['size'] ?? 0) < 1 || (int)$file['size'] > 10 * 1024 * 1024) {
      http_response_code(400);
      exit('Ongeldig bestand (maximaal 10 MB).');
    }
    $types = ['application/pdf'=>'pdf','image/jpeg'=>'jpg','image/png'=>'png'];
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    if (!isset($types[$mime])) {
      http_response_code(415);
      exit('Alleen PDF, JPG en PNG toegestaan.');
    }
    try { $storage = \Brebo\Office\Finance\OfficeFinancePrivateStorageRoot::resolve(true); }
    catch (\Throwable) { http_response_code(503); exit('Private uploadopslag niet ingericht.'); }
    if (!is_string($storage)) { http_response_code(503); exit('Private uploadopslag niet ingericht.'); }
    // Never serve uploads directly. Persist only a random file name; no posting to Moneybird.
    $name = bin2hex(random_bytes(24)) . '.' . $types[$mime];
    $destination = rtrim($storage, '/') . '/' . $name;
    if (!move_uploaded_file($file['tmp_name'], $destination)) {
      http_response_code(503);
      exit('Upload niet opgeslagen.');
    }
    chmod($destination, 0600);
    header('Location: ' . \Brebo\Office\Intake\OfficeMount::route($view === 'new' ? 'finance/nieuw' : 'finance/factuur', $view === 'new' ? ['uploaded'=>'1'] : ['id'=>$invoiceId,'uploaded'=>'1']), true, 303);
    exit;
  }
  if (in_array($view, ['dashboard','dossier','draft','new','payments'], true) && \Brebo\Office\Intake\OfficeMount::isTest()) {
    $access = new \Brebo\Office\Finance\OfficeFinanceAccess($db, $operator->operatorId);
    if (!$access->allows()) throw new \DomainException('Finance access required');
    $scope = null;
    if ($projectId !== null) {
      foreach ($access->draftProjects() as $project) {
        if ((int)$project['office_project_id'] === $projectId) { $scope = $project; break; }
      }
      if ($scope === null) throw new \OutOfBoundsException('Project unavailable');
    }
    $data = ['project' => $scope, 'finance_unlinked_project' => true];
    if ($view === 'payments' && $method === 'GET' && $projectId === null && getenv('OFFICE_FINANCE_CENTER_ENABLED') === 'enabled' && isset($_GET['queue'])) {
      header('Location: ' . \Brebo\Office\Intake\OfficeMount::route('finance/administratie', ['tab'=>'purchases']), true, 302);
      exit;
    }
  } else {
  $data = (new \Brebo\Office\Finance\OfficeFinanceApplication($db, \Brebo\Office\Finance\OfficeFinanceReadConnection::fromEnvironment(), getenv('OFFICE_FINANCE_TABLE_PREFIX') ?: ''))->read($operator->operatorId, $invoiceId, $projectId);
  }
  if ($view === 'dossier') {
    if (!\Brebo\Office\Intake\OfficeMount::isTest()) {
      throw new \OutOfBoundsException();
    }
    $dossierId = filter_var(
      $_GET['id'] ?? '',
      FILTER_VALIDATE_INT,
      ['options' => ['min_range' => 1]]
    );
    if ($dossierId === false) {
      throw new \OutOfBoundsException();
    }
    if($method==='GET'&&getenv('OFFICE_FINANCE_CENTER_ENABLED')==='enabled'){
      require_once dirname(__DIR__).'/src/Finance/Center/Ledger.php';
      $q=$db->prepare("SELECT id FROM office_finance_postings WHERE source_kind='purchase' AND source_id=? AND status='booked'");$q->execute([(int)$dossierId]);$booking=$q->fetchColumn();
      if($booking!==false){(new \Brebo\Office\Finance\Center\Ledger($db,$operator->operatorId))->get((int)$booking);header('Location: /office-test/finance/administratie?tab=purchases&posting='.(int)$booking,true,302);exit;}
    }
    $data['registered_dossier'] =
      (new \Brebo\Office\Finance\OfficeFinanceDraftRegister($db))
      ->findVisible($operator->operatorId, (int)$dossierId);

    // Document authorization is the native dossier ACL above, independent of the optional conversation store.
    if (!isset($_GET['document'])) {
      require_once dirname(__DIR__) . '/src/Questions/OfficeConversationAccess.php';
      require_once dirname(__DIR__) . '/src/Questions/OfficeFinanceConversationAccess.php';
      require_once dirname(__DIR__) . '/src/Questions/OfficeQuestionService.php';
      $data['question_recipients'] = [];
      try {
        $data['invoice_questions'] =
          (new \Brebo\Office\Questions\OfficeQuestionService(
              $db,
              \Brebo\Office\Questions\OfficeFinanceConversationAccess::create($db)
            ))
          ->listForEntity($operator->operatorId,'finance','invoice',(int)$dossierId);
        if ((new \Brebo\Office\Finance\OfficeFinanceAccess($db,$operator->operatorId))->allows('draft_edit')) {
          $data['question_recipients'] = $db->query(
            'SELECT id FROM office_operator_accounts WHERE active=1 ORDER BY id'
          )->fetchAll(PDO::FETCH_COLUMN);
        }
      } catch (\PDOException $questionError) {
        // Missing optional conversation tables in a partially provisioned test environment.
        // Do not suppress authorization failures or other database failures.
        if ((string)$questionError->getCode() !== '42S02') throw $questionError;
        $data['invoice_questions_unavailable'] = true;
        unset($data['invoice_questions']);
        $data['question_recipients'] = [];
        error_log('OFFICE_FINANCE_QUESTIONS_SCHEMA_MISSING');
      }
    }

    $financeAccess =
      new \Brebo\Office\Finance\OfficeFinanceAccess($db, $operator->operatorId);
    $data['can_edit_dossier'] = $financeAccess->allows('draft_edit');
    $data['editable_projects'] = $data['can_edit_dossier']
      ? $financeAccess->draftProjects()
      : [];
    $data['finance_script_nonce'] = $financeScriptNonce;
  }

  if ($view === 'dossier' && isset($_GET['document'])) {
    if ($method !== 'GET' || (string)$_GET['document'] !== '1') {
      throw new \OutOfBoundsException();
    }

    $documents = $data['registered_dossier']['documents'] ?? [];
    if (count($documents) !== 1) {
      throw new \OutOfBoundsException();
    }

    $document = $documents[0];
    $filename = (string)($document['storage_reference'] ?? '');
    $sha = (string)($document['sha256'] ?? '');
    $mime = (string)($document['mime_type'] ?? '');

    if (!preg_match('/^[a-f0-9]{48}\.(pdf|jpg|png)$/D', $filename)
      || !preg_match('/^[a-f0-9]{64}$/D', $sha)
      || !in_array($mime, ['application/pdf','image/jpeg','image/png'], true)) {
      throw new \OutOfBoundsException();
    }

    try { $root = \Brebo\Office\Finance\OfficeFinancePrivateStorageRoot::resolve(false); }
    catch (\Throwable) { throw new \OutOfBoundsException(); }
    if (!is_string($root)) throw new \OutOfBoundsException();

    $file = $root . '/' . $filename;

    if (!is_file($file) || is_link($file)
      || filesize($file) < 1 || filesize($file) > 10 * 1024 * 1024
      || !hash_equals($sha, hash_file('sha256', $file))) {
      throw new \OutOfBoundsException();
    }

    header_remove('X-Frame-Options');
    header("Content-Security-Policy: default-src 'none'; object-src 'none'; base-uri 'none'; frame-ancestors 'self'");
    header('Content-Type: ' . $mime);
    header('Content-Disposition: inline; filename="factuur.' . pathinfo($filename, PATHINFO_EXTENSION) . '"');
    header('Content-Length: ' . filesize($file));
    header('X-Content-Type-Options: nosniff');
    readfile($file);
    exit;
  }

  if (in_array($view, ['invoice','new','draft','dossier'], true)) $data['upload_csrf'] = $_SESSION['finance_upload_csrf'];
  if ($view === 'draft') {
    if (!\Brebo\Office\Intake\OfficeMount::isTest()) throw new \OutOfBoundsException();
    $draftId = $_GET['id'] ?? '';
    if (!is_string($draftId) || !preg_match('/^[a-f0-9]{32}$/D', $draftId)) throw new \OutOfBoundsException();
    try { $root = \Brebo\Office\Finance\OfficeFinancePrivateStorageRoot::resolve(false); }
    catch (\Throwable) { throw new \OutOfBoundsException(); }
    if (!is_string($root)) throw new \OutOfBoundsException();
    $metaFile = $root . '/' . $draftId . '.json';
    if (!is_file($metaFile) || is_link($metaFile)) throw new \OutOfBoundsException();
    $record = json_decode((string)file_get_contents($metaFile), true);
    if (!is_array($record) || ($record['id'] ?? '') !== $draftId || ($record['operator_id'] ?? null) != $operator->operatorId) throw new \OutOfBoundsException();
    $filename = $record['file'] ?? '';
    $mime = $record['mime'] ?? '';
    if (!is_string($filename) || !preg_match('/^[a-f0-9]{48}\.(pdf|jpg|png)$/D', $filename)
      || !in_array($mime, ['application/pdf','image/jpeg','image/png'], true)) throw new \OutOfBoundsException();
    $filePath = $root . '/' . $filename;
    if (!is_file($filePath) || is_link($filePath) || filesize($filePath) > 10 * 1024 * 1024) throw new \OutOfBoundsException();
    if (hash_file('sha256', $filePath) !== ($record['sha256'] ?? '')) throw new \OutOfBoundsException();
    require_once dirname(__DIR__) . '/src/Finance/OfficeInvoiceExtractionProposal.php';
    $data['draft'] = ['id'=>$draftId,'created_at'=>$record['created_at'] ?? '', 'status'=>$record['status'] ?? '', 'mime'=>$mime,'review'=>is_array($record['review'] ?? null) ? $record['review'] : [], 'extraction'=>is_array($record['extraction'] ?? null) ? $record['extraction'] : null, 'proposals'=>is_string($record['extraction']['text'] ?? null) ? \Brebo\Office\Finance\OfficeInvoiceExtractionProposal::fromText($record['extraction']['text']) : []];
    require_once dirname(__DIR__) . '/src/Finance/OfficeInvoiceLineProposal.php';
    // Provider result is a separately labelled proposal, never a reviewed value.
    if(is_array($record['moneybird_recognition']??null)&&($record['moneybird_recognition']['source_sha256']??null)===$record['sha256'])
      $data['draft']['moneybird_recognition']=$record['moneybird_recognition'];
    $data['draft']['source_kind']=($record['source']['kind']??'')==='functional_mail_attachment'?'functional_mail_attachment':'upload';
    $data['draft']['line_proposals'] = is_string($record['extraction']['text'] ?? null)
      ? \Brebo\Office\Finance\OfficeInvoiceLineProposal::fromText($record['extraction']['text']) : [];
    // Advisory scan: same operator's private drafts, not imported invoices.
    $number = trim((string)($record['review']['invoice_number'] ?? ''));
    if ($number === '') $number = trim((string)($data['draft']['proposals']['invoice_number']['value'] ?? ''));
    $matches = [];
    $unverifiedMatches = [];
    if ($number !== '') {
      foreach (glob($root . '/*.json') ?: [] as $otherFile) {
        if ($otherFile === $metaFile || is_link($otherFile) || !is_file($otherFile)) continue;
        $other = json_decode((string)file_get_contents($otherFile), true);
        if (!is_array($other) || ($other['operator_id'] ?? null) != $operator->operatorId) continue;
        $otherId = (string)($other['id'] ?? '');
        if (!preg_match('/^[a-f0-9]{32}$/D', $otherId)) continue;
        $otherNumber = trim((string)($other['review']['invoice_number'] ?? ''));
        if ($otherNumber === '' && is_string($other['extraction']['text'] ?? null)) {
          $otherProposal = \Brebo\Office\Finance\OfficeInvoiceExtractionProposal::fromText($other['extraction']['text']);
          $otherNumber = trim((string)($otherProposal['invoice_number']['value'] ?? ''));
        }
        if ($otherNumber === '' || strcasecmp($number, $otherNumber) !== 0) continue;
        $supplier = trim((string)($record['review']['supplier_name'] ?? ''));
        $otherSupplier = trim((string)($other['review']['supplier_name'] ?? ''));
        if ($supplier === '' || $otherSupplier === '') {
          $unverifiedMatches[] = $otherId;
          continue;
        }
        if (strcasecmp($supplier, $otherSupplier) !== 0) continue;
        $matches[] = $otherId;
      }
    }
    $data['draft']['duplicate_candidates'] = array_slice($matches, 0, 20);
    $data['draft']['unverified_duplicate_candidates'] = array_slice($unverifiedMatches, 0, 20);
    $access = new \Brebo\Office\Finance\OfficeFinanceAccess($db, $operator->operatorId);
    $projectChoices = [];
    foreach ($access->draftProjects() as $project) {
      $projectChoices[(int)$project['office_project_id']] = (string)$project['title'];
    }
    $data['draft']['project_choices'] = $projectChoices;
    $data['draft']['review_lines'] = $record['review_lines'] ?? null;
    $data['draft']['script_nonce'] = $financeScriptNonce;
    $data['draft']['office_project_id'] = $record['office_project_id'] ?? null;
    $data['draft']['registration_available'] = false;
    if (\Brebo\Office\Finance\OfficeFinanceNativeSourceSchema::available($db)) {
      $registration = new \Brebo\Office\Finance\OfficeFinanceNativeRegistration($db);
      $registered = $registration->registeredId((string)$operator->operatorId,$record);
      if ($registered !== null) {
        $data['draft']['registered'] = true;
        try {
          (new \Brebo\Office\Finance\OfficeFinanceDraftRegister($db))->findVisible((string)$operator->operatorId,$registered);
          $data['draft']['registered_invoice_id'] = $registered;
        } catch (\DomainException|\OutOfBoundsException $ignored) {}
      } elseif ($access->allows('draft_edit')) {
        $data['draft']['registration_available'] = true;
        if (($record['status'] ?? '') === 'manual_review_complete'
          && (string)($record['reviewed_by'] ?? '') === (string)$operator->operatorId
          && isset($projectChoices[(int)($record['office_project_id'] ?? 0)])
          && \Brebo\Office\Finance\OfficeFinanceDraftCompleteness::isComplete($record)) {
          $data['draft']['review_token'] = \Brebo\Office\Finance\OfficeFinanceNativeRegistration::reviewToken($record);
        }
      }
    }

    $data['draft']['imported_duplicate_candidates'] = $number === '' ? [] :
      (new \Brebo\Office\Finance\OfficeFinanceApplication(
        $db, \Brebo\Office\Finance\OfficeFinanceReadConnection::fromEnvironment(),
        getenv('OFFICE_FINANCE_TABLE_PREFIX') ?: ''
      ))->duplicateInvoiceCandidates($operator->operatorId, $number, trim((string)($record['review']['supplier_name'] ?? '')));

    if (($_GET['document'] ?? '') === '1') {
      header('Content-Type: ' . $mime);
      header('Content-Disposition: inline; filename="factuurconcept.' . pathinfo($filename, PATHINFO_EXTENSION) . '"');
      // The authenticated PDF viewer needs its own browser context; keep the
      // document private and non-cacheable without sandboxing the PDF plugin.
      header("Content-Security-Policy: default-src 'none'; object-src 'none'; base-uri 'none'; frame-ancestors 'self'");
      header('X-Content-Type-Options: nosniff');
      header('Content-Length: ' . filesize($filePath));
      readfile($filePath);
      exit;
    }
  }
  if ($view === 'new') {
    try { $storage = \Brebo\Office\Finance\OfficeFinancePrivateStorageRoot::resolve(false); }
    catch (\Throwable) { $storage = null; }
    $drafts = [];
    $data['can_upload_drafts']=(new \Brebo\Office\Finance\OfficeFinanceAccess($db,$operator->operatorId))->allows('draft_edit');
    $data['extraction_queue_enabled']=\Brebo\Office\Finance\OfficeFinanceExtractionQueue::enabled();
    $data['finance_script_nonce']=$financeScriptNonce;
    $batch=$_SESSION['finance_upload_batch']??null;
    if(is_array($batch)&&($batch['actor']??null)===(string)$operator->operatorId)$data['upload_batch_results']=$batch['rows']??[];
    unset($_SESSION['finance_upload_batch']);
    if($data['can_upload_drafts']&&getenv('OFFICE_NATIVE_MAIL_SCHEMA_VERIFIED')==='enabled'){
      try{$data['finance_mail_candidates']=(new \Brebo\Office\Finance\OfficeFinanceMailIntake($db))->candidates((string)$operator->operatorId);}
      catch(\Throwable $mailError){$data['finance_mail_candidates']=[];$data['finance_mail_unavailable']=true;}
    }
    if (is_string($storage) && is_dir($storage) && !is_link($storage)) {
      foreach (glob(rtrim($storage, '/') . '/*.json') ?: [] as $metadataFile) {
        if (!is_file($metadataFile) || is_link($metadataFile)) continue;
        $record = json_decode((string)file_get_contents($metadataFile), true);
        if (!is_array($record) || ($record['operator_id'] ?? null) != $operator->operatorId) continue;
        if (!is_string($record['id'] ?? null) || !preg_match('/^[a-f0-9]{32}$/D', $record['id'])) continue;
        $drafts[] = [
          'id'=>$record['id'],
          'created_at'=>(string)($record['created_at'] ?? ''),
          'status'=>(string)($record['status'] ?? 'unknown'),
          'mime'=>(string)($record['mime'] ?? ''),
          'extraction_status'=>(string)($record['extraction']['status']??''),
          'queue_state'=>(string)($record['extraction_queue']['state']??''),
          'original_name'=>(string)($record['original_name']??''),
        ];
      }
    }
    usort($drafts, static fn(array $a, array $b): int => strcmp($b['created_at'], $a['created_at']));
    $data['drafts'] = array_slice($drafts, 0, 50);
  }

  if ($view === 'dashboard' && \Brebo\Office\Intake\OfficeMount::isTest()) {
    $data['registered_drafts'] = (new \Brebo\Office\Finance\OfficeFinanceDraftRegister($db))
      ->visible($operator->operatorId, $projectId);
  }

  if ($view === 'payments' && \Brebo\Office\Intake\OfficeMount::isTest() && $projectId===null) {
    $hasBankGrant = (new \Brebo\Office\Finance\OfficeFinanceAccess($db, $operator->operatorId))->allowsBankRead();
    $bankEnabled = getenv('OFFICE_MONEYBIRD_BANK_READ_ENABLED') === 'enabled';
    $data['bank_read_allowed'] = $hasBankGrant && $bankEnabled;
    // Do not reveal configuration state to an operator lacking the real bank grant.
    $data['bank_read_state'] = !$hasBankGrant ? 'permission_missing' : ($bankEnabled ? 'ready' : 'disabled');
    if ($data['bank_read_allowed']) {
      try {
        $data['bank_snapshot'] = \Brebo\Office\Finance\OfficeMoneybirdBankApiClient::fetch();
      } catch (\Throwable $bankError) {
        $data['bank_snapshot'] = null;
      }
      // This separate, read-only comparison must never hide an otherwise available bank snapshot.
      if($view==='payments'&&$projectId===null&&is_array($data['bank_snapshot'])
          &&getenv('OFFICE_FINANCE_CENTER_ENABLED')==='enabled'
          &&getenv('OFFICE_SALES_SCHEMA_VERIFIED')==='enabled'){
        try {
          $today=(new DateTimeImmutable('now',new DateTimeZone('Europe/Amsterdam')))->format('Y-m-d');
          $data['bank_reference_check']=\Brebo\Office\Finance\OfficeBankReferenceCheck::read($db,$operator->operatorId,$data['bank_snapshot'],$today);
        } catch (\Throwable $referenceError) {
          $data['bank_reference_check']=null;
        }
      }
    }
  }

  if($view==='dossier'&&\Brebo\Office\Intake\OfficeMount::isTest()){
    $data['can_bank_match']=$financeAccess->allowsBankRead()&&getenv('OFFICE_FINANCE_CENTER_ENABLED')==='enabled'&&getenv('OFFICE_MONEYBIRD_BANK_READ_ENABLED')==='enabled';
  }
  if($view==='payments'&&is_array($data['bank_snapshot']??null)&&is_array($data['bank_reference_check']??null)){
    require_once dirname(__DIR__).'/src/Finance/OfficeBankMatchSearch.php';
    $matchType=null;$matchId=null;
    if(isset($_GET['match_type'])||isset($_GET['match_id'])){
      if(!is_string($_GET['match_type']??null)||!in_array($_GET['match_type'],['sale','expense','draft'],true)
         ||!($matchId=filter_var($_GET['match_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])))throw new \OutOfBoundsException();
      $matchType=$_GET['match_type'];
    }
    try{$data['bank_match_results']=(new \Brebo\Office\Finance\OfficeBankMatchSearch($db,(string)$operator->operatorId))->read($data['bank_snapshot'],$data['bank_reference_check'],$matchType,$matchId);}
    catch(PDOException $e){$data['bank_match_results']=null;}
  }

  if($view==='payments'&&($method==='POST'||isset($_GET['bank_ref']))){
    if(!\Brebo\Office\Intake\OfficeMount::isTest()||$projectId!==null||empty($data['bank_read_allowed'])
        ||!is_array($data['bank_snapshot']??null)||!is_array($data['bank_reference_check']??null))throw new \DomainException('Bankkoppeling niet beschikbaar.');
    require_once dirname(__DIR__).'/src/Finance/OfficeBankMutationLink.php';
    $ref=$method==='POST'?($_POST['bank_ref']??null):($_GET['bank_ref']??null);
    if(!is_string($ref))throw new \OutOfBoundsException();
    $linker=new \Brebo\Office\Finance\OfficeBankMutationLink($db,(string)$operator->operatorId);
    $review=$linker->review($data['bank_snapshot'],$data['bank_reference_check'],$ref,$data['bank_match_results']['suggestions'][$ref]??[],$data['bank_match_results']['selected']??null);
    $review['csrf']=(string)$_SESSION['finance_upload_csrf'];
    if($method==='POST'){
      if(($_POST['action']??null)!=='bank_link'||!is_string($_POST['csrf']??null)
          ||!hash_equals($review['csrf'],$_POST['csrf'])||($_POST['confirmed']??null)!=='yes')throw new \DomainException('Actie niet bevestigd.');
      try{
        $linker->confirm($review,$_POST,$today);
        header('Location: /office-test/finance/betaalcentrum?bank_ref='.rawurlencode($ref).'#bank-link',true,303);exit;
      }catch(\InvalidArgumentException|\DomainException $e){$review['error']=$e->getMessage();}
      catch(PDOException $e){$review['error']='Koppeling niet opgeslagen. Controleer of de referentie al is verwerkt.';}
    }
    $data['bank_link_review']=$review;
  }
  if($view==='payments')$data['finance_script_nonce']=$financeScriptNonce;

  if ($view === 'dashboard' && \Brebo\Office\Intake\OfficeMount::isTest()
      && getenv('OFFICE_SALES_ENABLED') === 'enabled' && getenv('OFFICE_SALES_SCHEMA_VERIFIED') === 'enabled') {
    require_once dirname(__DIR__).'/src/Finance/OfficeFinanceSalesOverview.php';
    try {
      $today=(new DateTimeImmutable('now',new DateTimeZone('Europe/Amsterdam')))->format('Y-m-d');
      $data['sales_overview']=\Brebo\Office\Finance\OfficeFinanceSalesOverview::read($db,$operator->operatorId,$projectId,$today);
    } catch (PDOException $salesSourceError) {
      $data['sales_overview']=['available'=>false];
    }
  }

  $queue = is_string($_GET['queue'] ?? null) ? $_GET['queue'] : '';
  $search = is_string($_GET['q'] ?? null) ? substr($_GET['q'],0,120) : '';
  $page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]) ?: 1;
  if($view==='dossier' && getenv('OFFICE_MATERIALS_ENABLED')==='enabled'){
    require_once dirname(__DIR__).'/src/Materials/OfficeMaterialAccess.php';
    $materialAccess=new \Brebo\Office\Materials\OfficeMaterialAccess($db);
    $data['can_import_materials']=$materialAccess->allows($operator->operatorId,'read')&&$materialAccess->allows($operator->operatorId,'import');
  }
  $html = \Brebo\Office\Finance\OfficeFinanceView::render($data, $view, $queue, $page, $search);
} catch (\DomainException $e) {
  http_response_code(403);
  exit('Geen toegang tot Finance.');
} catch (\OutOfBoundsException $e) {
  http_response_code(404);
  exit('Factuur niet beschikbaar.');
} catch (Throwable $e) {
  // Operational detail only in the private server log; never expose credentials or invoice data.
  error_log('OFFICE_FINANCE_FAILURE class='.get_class($e).' code='.(string)$e->getCode()
    .' file='.basename($e->getFile()).' line='.$e->getLine());
  http_response_code(503);
  exit('Finance is tijdelijk niet beschikbaar.');
}
header('Content-Type: text/html; charset=utf-8');
echo $html;

